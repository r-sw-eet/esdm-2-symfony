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
use App\Shared\Subscription\StoreFailure;

use function Amp\async;
use function Amp\delay;

/**
 * A PostgreSQL connection whose reads end at a client-side deadline: a frozen host never answers, so a
 * server-side statement timeout cannot fire. At the deadline the socket is dropped at once.
 * The feed and the health probe go through it.
 * It runs on pecl-pq: ext-pgsql drains a busy link when it is freed, which blocks on a frozen host.
 */
final class DeadlineConnection implements Sql
{
    private ?PostgresConnection $link = null;
    private bool $listening = false;
    private bool $notified = false;
    private ?DeferredFuture $wake = null;
    private ?float $statementAt = null;
    /** @var Future<null>|null ends when the server is done with the connection that was given up last */
    private ?Future $leaving = null;

    public function __construct(
        private readonly string $url,
        private readonly int $deadlineMs = StoreConnection::READ_DEADLINE_MS,
        private readonly int $connectMs = StoreConnection::PG_CONNECT_TIMEOUT_MS,
        private readonly ?int $statementMs = null,
    ) {
    }

    /**
     * Every row of one statement, or a timeout when the store has not answered within the deadline.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $params = [], int $deadlineMs = StoreConnection::READ_DEADLINE_MS): array
    {
        return $this->within(min($deadlineMs, $this->deadlineMs), function () use ($sql, $params): array {
            $link = $this->link();
            $this->statementAt = microtime(true);
            $rows = [];
            foreach ($link->execute($sql, $params) as $row) {
                $rows[] = $row;
            }
            $this->statementAt = null;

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
     *
     * @return bool whether to read now: after a notification, and once when it begins to listen
     */
    public function wait(string $channel, int $milliseconds): bool
    {
        $fresh = !$this->listening;
        try {
            $this->within($this->connectMs, fn () => $this->listen($channel));
        } catch (StoreFailure $e) {
            if ($e->state !== 'timeout') {
                throw $e;
            }

            return true;
        }
        if ($fresh) {
            return true;
        }
        if (!$this->notified) {
            $this->wake = new DeferredFuture();
            try {
                $this->wake->getFuture()->await(new TimeoutCancellation(max(1, $milliseconds) / 1000));
            } catch (CancelledException) {
                // no notification in time
            } catch (\Throwable $e) {
                // the connection was cut while nothing else was going on
                $this->close();

                throw SqlFailure::classify($e);
            } finally {
                $this->wake = null;
            }
        }
        $notified = $this->notified;
        $this->notified = false;

        return $notified;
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
            $this->giveUp($future);

            throw SqlFailure::timeout(sprintf('the event store gave no answer within %d ms', (int) round($seconds * 1000)), $e);
        } catch (PostgresQueryError $e) {
            if (!self::keepsTheLink($e)) {
                $this->close();
            }

            throw SqlFailure::classify($e);
        } catch (\Throwable $e) {
            $this->close();

            throw SqlFailure::classify($e);
        }
    }

    /**
     * The server may still work on the statement until its own bound ends it; the next connection waits for that, so
     * the store never holds more of them than the app counts.
     *
     * @param Future<mixed> $future
     */
    private function giveUp(Future $future): void
    {
        $link = $this->link;
        $left = $this->statementAt === null ? 0.0 : $this->statementAt + ($this->deadlineMs + StoreConnection::GIVEN_UP_MS) / 1000 - microtime(true);
        $this->statementAt = null;
        if ($link === null || $link->isClosed() || $left <= 0) {
            $this->close();

            return;
        }
        $this->link = null;
        $this->listening = false;
        $this->leaving = async(static function () use ($future, $link, $left): null {
            try {
                $future->await(new TimeoutCancellation($left));
            } catch (\Throwable) {
                // ended by its bound, or silent
            }
            $link->close();

            return null;
        });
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
        $this->leaving?->await();
        $this->leaving = null;

        return $this->link = self::open($this->url, $this->connectMs, $this->statementMs ?? $this->deadlineMs);
    }

    /** A new connection that gives up connecting after $connectMs; the server bounds each statement too. */
    public static function open(string $url, int $connectMs, int $statementMs): PostgresConnection
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException('DATABASE_URL is not a postgresql:// URL');
        }
        parse_str($parts['query'] ?? '', $options);
        $config = new PostgresConfig(
            $parts['host'],
            (int) ($parts['port'] ?? 5432),
            rawurldecode((string) ($parts['user'] ?? 'postgres')),
            rawurldecode((string) ($parts['pass'] ?? '')),
            ltrim((string) ($parts['path'] ?? '/postgres'), '/'),
            sslMode: $options['sslmode'] ?? null,
        );
        $link = PqConnection::connect($config, new TimeoutCancellation($connectMs / 1000));
        // the server ends a statement nobody waits for any more; and the append lock needs this isolation, whatever the
        // default of the database is
        $link->query(sprintf("SELECT set_config('default_transaction_isolation', 'read committed', false), set_config('statement_timeout', '%d', false), set_config('idle_in_transaction_session_timeout', '%d', false)", $statementMs, StoreConnection::IDLE_TRANSACTION_MS));

        return $link;
    }

    /** A refused statement (syntax, data) leaves the session as it was; anything else may have lost it. */
    public static function keepsTheLink(PostgresQueryError $e): bool
    {
        $state = (string) ($e->getDiagnostics()['sqlstate'] ?? '');

        return str_starts_with($state, '42') || str_starts_with($state, '22');
    }
}
