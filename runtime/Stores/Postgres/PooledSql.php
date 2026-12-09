<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Postgres\PostgresConnection;
use Amp\Postgres\PostgresQueryError;
use Amp\Sql\SqlConnectionException;
use Amp\TimeoutCancellation;
use Revolt\EventLoop;

use function Amp\async;

/**
 * The store server's pool: at most $size connections, shared by every call of the container's processes.
 * Each call ends at its deadline, the wait for a free connection included. The connection of a call past it counts
 * until the server has ended the statement, and the others are replaced, since they may lead to the same silence.
 */
final class PooledSql implements Sql
{
    /** The bounds the server sets a statement: the smallest one that the deadline of the call fits in. */
    private const BOUNDS_MS = [2_000, StoreConnection::READ_DEADLINE_MS, StoreConnection::WRITE_DEADLINE_MS];

    /** @var list<PostgresConnection> */
    private array $idle = [];
    private int $open = 0;
    private int $generation = 0;
    /** @var \WeakMap<PostgresConnection, int> the generation a connection was opened in */
    private \WeakMap $opened;
    /** @var \WeakMap<PostgresConnection, int> the bound a connection has now */
    private \WeakMap $bounds;
    /** @var list<DeferredFuture<null>> */
    private array $waiting = [];

    public function __construct(private readonly string $url, private readonly int $size)
    {
        $this->opened = new \WeakMap();
        $this->bounds = new \WeakMap();
    }

    public function rows(string $sql, array $params = [], int $deadlineMs = StoreConnection::READ_DEADLINE_MS): array
    {
        return $this->lease($deadlineMs, static fn (PostgresConnection $link): array => (new ExecutorSql($link))->rows($sql, $params));
    }

    public function close(): void
    {
        foreach ($this->idle as $link) {
            $link->close();
        }
        $this->open -= count($this->idle);
        $this->idle = [];
    }

    /** Every call from now on gets a connection opened after this; calls that still run finish on the old ones. */
    public function renew(): void
    {
        $this->generation++;
        $this->close();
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
        $bound = min([...array_filter(self::BOUNDS_MS, static fn (int $ms): bool => $ms >= $deadlineMs), StoreConnection::WRITE_DEADLINE_MS]);
        $held = null;
        $since = 0.0;
        $call = async(function () use ($work, $until, $bound, &$held, &$since): mixed {
            $link = $this->acquire($until, $bound);
            [$held, $since] = [$link, microtime(true)];
            try {
                // a call nobody waits for any more is never sent
                $until->throwIfRequested();
                if ($this->bounds[$link] !== $bound) {
                    $link->query(sprintf("SELECT set_config('statement_timeout', '%d', false)", $bound));
                    $this->bounds[$link] = $bound;
                    $until->throwIfRequested();
                    $since = microtime(true);
                }

                return $work($link);
            } catch (PostgresQueryError $e) {
                if (!DeadlineConnection::keepsTheLink($e)) {
                    $link->close();
                }
                if (($e->getDiagnostics()['sqlstate'] ?? '') === SqlFailure::READ_ONLY) {
                    $this->renew();
                }

                throw $e;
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
                $link = $held;
                EventLoop::delay(max(0.0, $since + ($bound + StoreConnection::GIVEN_UP_MS) / 1000 - microtime(true)), static fn () => $link->close());
                $this->renew();
            }

            throw SqlFailure::timeout(sprintf('the event store gave no answer within %d ms', $deadlineMs), $e);
        } catch (\Throwable $e) {
            throw SqlFailure::classify($e);
        }
    }

    private function acquire(TimeoutCancellation $until, int $bound): PostgresConnection
    {
        while (true) {
            while ($this->idle !== []) {
                // one that has the bound already needs no call to set it
                $fits = array_filter($this->idle, fn (PostgresConnection $l): bool => $this->bounds[$l] === $bound);
                $link = array_splice($this->idle, array_key_last($fits === [] ? $this->idle : $fits), 1)[0];
                if (!$link->isClosed()) {
                    return $link;
                }
                $this->open--;
            }
            if ($this->open < $this->size) {
                $this->open++;
                try {
                    $generation = $this->generation;
                    $link = DeadlineConnection::open($this->url, StoreConnection::PG_CONNECT_TIMEOUT_MS, $bound);
                    $this->opened[$link] = $generation;
                    $this->bounds[$link] = $bound;

                    return $link;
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
        if ($link->isClosed() || $this->opened[$link] !== $this->generation) {
            $link->close();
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
