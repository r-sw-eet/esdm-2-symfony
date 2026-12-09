<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** Where the PostgreSQL event store is, and the times a call to it may take. */
final class StoreConnection
{
    /** How long a feed read waits for the server's answer: the family's read deadline. */
    public const READ_DEADLINE_MS = 10_000;

    /** How long a whole append may take, the lock wait and the boundary reads included. */
    public const WRITE_DEADLINE_MS = 20_000;

    /** Connecting gives up after this, below the read deadline, so a refused credential surfaces as itself. */
    public const PG_CONNECT_TIMEOUT_MS = 5_000;

    /** The server ends a transaction that is idle this long, so a process that stands still cannot keep the append lock. */
    public const IDLE_TRANSACTION_MS = 5_000;

    /** A connection that was given up counts as open this long after the server had to end its statement. */
    public const GIVEN_UP_MS = 1_000;

    private ?StoreClient $client = null;

    /** @param string|null $server the socket of the container's store server; the store's calls go there when set */
    public function __construct(private readonly string $url, private readonly ?string $server = null)
    {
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

    public function close(): void
    {
        $this->client?->close();
    }

    /** A connection of its own whose reads end at the client's read deadline (feeds, boundary reads). */
    public function bounded(): DeadlineConnection
    {
        return new DeadlineConnection($this->url);
    }

    /** The server completes a schema change that takes longer than the app waits, such as an index on a large table. */
    public function unbounded(): DeadlineConnection
    {
        return new DeadlineConnection($this->url, self::WRITE_DEADLINE_MS, statementMs: 0);
    }

    public function url(): string
    {
        return $this->url;
    }
}
