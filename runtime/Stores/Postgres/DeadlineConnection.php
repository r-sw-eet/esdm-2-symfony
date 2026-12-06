<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Postgres\PostgresConfig;
use Amp\Postgres\PostgresConnection;
use Amp\Postgres\PostgresQueryError;
use Amp\Postgres\PqConnection;
use Amp\TimeoutCancellation;

use function Amp\async;
use function Amp\delay;

/**
 * A PostgreSQL connection whose reads end at a client-side deadline: a frozen host never answers, so a
 * server-side statement timeout cannot fire. At the deadline the socket is dropped at once (ReadTimeout).
 * Feeds, boundary reads and the health probe go through it; the writes keep their PDO connection.
 * It runs on pecl-pq: ext-pgsql drains a busy link when it is freed, which blocks on a frozen host.
 */
final class DeadlineConnection implements Sql
{
    private ?PostgresConnection $link = null;
    private bool $listening = false;
    private bool $notified = false;
    private ?DeferredFuture $wake = null;

    public function __construct(
        private readonly string $url,
        private readonly int $deadlineMs = StoreConnection::READ_DEADLINE_MS,
        private readonly int $connectMs = StoreConnection::PG_CONNECT_TIMEOUT_MS,
    ) {
    }

    /**
     * Every row of one statement, or ReadTimeout when the store has not answered within the deadline.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $params = [], int $deadlineMs = StoreConnection::READ_DEADLINE_MS): array
    {
        return $this->within(min($deadlineMs, $this->deadlineMs), function () use ($sql, $params): array {
            $rows = [];
            foreach ($this->link()->execute($sql, $params) as $row) {
                $rows[] = $row;
            }

            return $rows;
        });
    }

    /**
     * Starts the work at once and hands back its answer later, bounded from now: one read can run
     * beside another store's read (the health probe beside the read store's).
     *
     * @template T
     * @param \Closure(): T $work
     * @return \Closure(): T
     */
    public function later(int $deadlineMs, \Closure $work): \Closure
    {
        $until = microtime(true) + $deadlineMs / 1000;
        $future = async(function () use ($work): mixed {
            $this->link();

            return $work();
        });
        // one turn of the loop puts the request on the wire; its answer waits in the socket meanwhile
        delay(0.001);

        return function () use ($future, $until): mixed {
            return $this->settle($future, max(0.001, $until - microtime(true)));
        };
    }

    /**
     * Waits up to $milliseconds for a notification on the channel; a burst is one wake-up. A store that
     * does not answer simply sends nothing: the next read meets the deadline.
     */
    public function wait(string $channel, int $milliseconds): void
    {
        try {
            $this->within($this->connectMs, fn () => $this->listen($channel));
        } catch (ReadTimeout) {
            return;
        }
        if (!$this->notified) {
            $this->wake = new DeferredFuture();
            try {
                $this->wake->getFuture()->await(new TimeoutCancellation(max(1, $milliseconds) / 1000));
            } catch (CancelledException) {
                // no notification in time: the caller reads anyway
            } finally {
                $this->wake = null;
            }
        }
        $this->notified = false;
    }

    public function transaction(\Closure $work): mixed
    {
        throw new \LogicException('the reading connection writes nothing');
    }

    public function close(): void
    {
        $link = $this->link;
        $this->link = null;
        $this->listening = false;
        $link?->close();
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function within(int $deadlineMs, \Closure $work): mixed
    {
        return $this->settle(async($work), $deadlineMs / 1000);
    }

    /**
     * @template T
     * @param Future<T> $future
     * @return T
     */
    private function settle(Future $future, float $seconds): mixed
    {
        try {
            return $future->await(new TimeoutCancellation($seconds));
        } catch (CancelledException $e) {
            $future->ignore();
            $this->close();

            throw new ReadTimeout(sprintf('the event store gave no answer within %d ms', (int) round($seconds * 1000)), 0, $e);
        } catch (PostgresQueryError $e) {
            if (!self::keepsTheLink($e)) {
                $this->close();
            }

            throw self::asPdo($e);
        } catch (\Throwable $e) {
            $this->close();

            throw $e;
        }
    }

    private function listen(string $channel): void
    {
        $link = $this->link();
        if ($this->listening) {
            return;
        }
        $listener = $link->listen($channel);
        $this->listening = true;
        async(function () use ($listener, $link): void {
            try {
                foreach ($listener as $_notification) {
                    $this->notified = true;
                    $this->wake?->complete();
                    $this->wake = null;
                }
            } catch (\Throwable) {
                // the connection ended: the next call opens a new one and listens again
            }
            if ($this->link === $link) {
                $this->listening = false;
            }
        })->ignore();
    }

    private function link(): PostgresConnection
    {
        if ($this->link !== null && !$this->link->isClosed()) {
            return $this->link;
        }
        $this->listening = false;

        return $this->link = self::open($this->url, $this->connectMs, $this->deadlineMs);
    }

    /** A new connection that gives up connecting after $connectMs; the server bounds each statement too. */
    public static function open(string $url, int $connectMs, int $statementMs): PostgresConnection
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException('DATABASE_URL is not a postgresql:// URL');
        }
        $config = new PostgresConfig(
            $parts['host'],
            (int) ($parts['port'] ?? 5432),
            rawurldecode((string) ($parts['user'] ?? 'postgres')),
            rawurldecode((string) ($parts['pass'] ?? '')),
            ltrim((string) ($parts['path'] ?? '/postgres'), '/'),
        );
        $link = PqConnection::connect($config, new TimeoutCancellation($connectMs / 1000));
        // the server's own bound beside the client's, so a slow statement does not outlive its reader
        $link->query('SET statement_timeout = ' . $statementMs);

        return $link;
    }

    /** A refused statement (syntax, data) leaves the session as it was; anything else may have lost it. */
    public static function keepsTheLink(PostgresQueryError $e): bool
    {
        $state = (string) ($e->getDiagnostics()['sqlstate'] ?? '');

        return str_starts_with($state, '42') || str_starts_with($state, '22');
    }

    /** The SQLSTATE in the text, as PDO writes it, so one classifier reads both clients. */
    public static function asPdo(PostgresQueryError $e): \PDOException
    {
        return new \PDOException(sprintf('SQLSTATE[%s]: %s', (string) ($e->getDiagnostics()['sqlstate'] ?? ''), $e->getMessage()), 0, $e);
    }
}
