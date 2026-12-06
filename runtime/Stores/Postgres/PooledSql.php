<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Postgres\PostgresConnection;
use Amp\Postgres\PostgresQueryError;
use Amp\Sql\SqlConnectionException;
use Amp\TimeoutCancellation;

use function Amp\async;

/**
 * The store server's pool: at most $size connections, shared by every call of the container's processes.
 * Each call ends at its deadline, the wait for a free connection included; a call past it drops its
 * connection at once, so a frozen host never holds a caller.
 */
final class PooledSql implements Sql
{
    /** @var list<PostgresConnection> */
    private array $idle = [];
    private int $open = 0;
    /** @var list<DeferredFuture<null>> */
    private array $waiting = [];

    public function __construct(private readonly string $url, private readonly int $size)
    {
    }

    public function rows(string $sql, array $params = [], int $deadlineMs = StoreConnection::READ_DEADLINE_MS): array
    {
        return $this->lease($deadlineMs, static fn (PostgresConnection $link): array => (new ExecutorSql($link))->rows($sql, $params));
    }

    public function transaction(\Closure $work): mixed
    {
        return $this->lease(StoreConnection::WRITE_DEADLINE_MS, static function (PostgresConnection $link) use ($work): mixed {
            $transaction = $link->beginTransaction();
            try {
                $result = $work(new ExecutorSql($transaction));
                $transaction->commit();

                return $result;
            } catch (\Throwable $e) {
                if ($transaction->isActive()) {
                    try {
                        $transaction->rollback();
                    } catch (\Throwable) {
                        // the connection went with the transaction; the lease drops it
                    }
                }

                throw $e;
            }
        });
    }

    /** How many connections the pool holds now, idle or in use. */
    public function connections(): int
    {
        return $this->open;
    }

    /**
     * @template T
     * @param \Closure(PostgresConnection): T $work
     * @return T
     */
    private function lease(int $deadlineMs, \Closure $work): mixed
    {
        $until = new TimeoutCancellation($deadlineMs / 1000);
        $held = null;
        $call = async(function () use ($work, $until, &$held): mixed {
            $link = $this->acquire($until);
            $held = $link;
            try {
                return $work($link);
            } catch (PostgresQueryError $e) {
                if (!DeadlineConnection::keepsTheLink($e)) {
                    $link->close();
                }

                throw DeadlineConnection::asPdo($e);
            } catch (SqlConnectionException $e) {
                $link->close();

                throw $e;
            } finally {
                $held = null;
                $this->release($link);
            }
        });
        try {
            return $call->await($until);
        } catch (CancelledException $e) {
            $call->ignore();
            if ($held instanceof PostgresConnection) {
                $held->close();
            }

            throw new ReadTimeout(sprintf('the event store gave no answer within %d ms', $deadlineMs), 0, $e);
        }
    }

    private function acquire(TimeoutCancellation $until): PostgresConnection
    {
        while (true) {
            while ($this->idle !== []) {
                $link = array_pop($this->idle);
                if (!$link->isClosed()) {
                    return $link;
                }
                $this->open--;
            }
            if ($this->open < $this->size) {
                $this->open++;
                try {
                    return DeadlineConnection::open($this->url, StoreConnection::PG_CONNECT_TIMEOUT_MS, StoreConnection::WRITE_DEADLINE_MS);
                } catch (\Throwable $e) {
                    $this->open--;
                    $this->wakeOne();

                    throw $e;
                }
            }
            $turn = new DeferredFuture();
            $this->waiting[] = $turn;
            try {
                $turn->getFuture()->await($until);
            } catch (CancelledException $e) {
                $this->waiting = array_values(array_filter($this->waiting, static fn (DeferredFuture $w): bool => $w !== $turn));

                throw $e;
            }
        }
    }

    private function release(PostgresConnection $link): void
    {
        if ($link->isClosed()) {
            $this->open--;
        } else {
            $this->idle[] = $link;
        }
        $this->wakeOne();
    }

    private function wakeOne(): void
    {
        $next = array_shift($this->waiting);
        $next?->complete();
    }
}
