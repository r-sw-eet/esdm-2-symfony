<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/**
 * One PDO connection to the PostgreSQL event store, opened on first use. A statement that fails drops
 * it, so the next step connects again: after a restart of the server, or with a credential it refuses.
 */
final class StoreConnection
{
    /** How long a feed read waits for the server's answer: the family's read deadline. */
    public const READ_DEADLINE_MS = 10_000;

    /** How long a whole append may take, the lock wait and the boundary reads included. */
    public const WRITE_DEADLINE_MS = 20_000;

    /** Connecting gives up after this, below the read deadline, so a refused credential surfaces as itself. */
    public const PG_CONNECT_TIMEOUT_MS = 5_000;

    private ?\PDO $pdo = null;
    private int $opens = 0;
    private ?StoreClient $client = null;

    /**
     * @param int|null $statementTimeoutMs a server-side bound on every statement of this connection
     * @param string|null $server the socket of the container's store server; the store's calls go there when set
     */
    public function __construct(
        private readonly string $url,
        private readonly ?int $statementTimeoutMs = null,
        private readonly ?string $server = null,
    ) {
    }

    /** The container's store server, or null when this process talks to the store itself. */
    public function client(): ?StoreClient
    {
        if ($this->server === null || $this->server === '') {
            return null;
        }

        return $this->client ??= new StoreClient($this->server);
    }

    /** The socket the store server listens on, or null. */
    public function server(): ?string
    {
        return $this->server === '' ? null : $this->server;
    }

    /** How often this connection was opened: a session state such as LISTEN belongs to one opening. */
    public function opens(): int
    {
        return $this->opens;
    }

    /**
     * @template T
     * @param \Closure(\PDO): T $work
     * @return T
     */
    public function run(\Closure $work): mixed
    {
        try {
            return $work($this->pdo());
        } catch (\Throwable $e) {
            if ($this->pdo !== null && $this->pdo->inTransaction()) {
                try {
                    $this->pdo->rollBack();
                } catch (\Throwable) {
                    $this->pdo = null; // the connection is gone with its transaction
                }
            }
            // a refused precondition leaves the connection as it was; a failed statement may have lost it
            if ($e instanceof \PDOException) {
                $this->pdo = null;
            }

            throw $e;
        }
    }

    public function close(): void
    {
        $this->pdo = null;
        $this->client?->close();
    }

    /** A connection of its own whose reads end at the client's read deadline (feeds, boundary reads). */
    public function bounded(): DeadlineConnection
    {
        return new DeadlineConnection($this->url);
    }

    public function url(): string
    {
        return $this->url;
    }

    private function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $pdo = $this->open(intdiv(self::PG_CONNECT_TIMEOUT_MS, 1000));
            if ($this->statementTimeoutMs !== null) {
                $pdo->exec('SET statement_timeout = ' . $this->statementTimeoutMs);
            }
            $this->pdo = $pdo;
            $this->opens++;
        }

        return $this->pdo;
    }

    private function open(int $timeoutSeconds): \PDO
    {
        $parts = parse_url($this->url);
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException('DATABASE_URL is not a postgresql:// URL');
        }
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], (int) ($parts['port'] ?? 5432), ltrim((string) ($parts['path'] ?? '/postgres'), '/'));

        return new \PDO($dsn, rawurldecode((string) ($parts['user'] ?? 'postgres')), rawurldecode((string) ($parts['pass'] ?? '')), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_TIMEOUT => $timeoutSeconds,
        ]);
    }
}
