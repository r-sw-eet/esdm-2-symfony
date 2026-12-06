<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** The statements of the event store, run on one process's own connection or on the store server's pool. */
interface Sql
{
    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $params = [], int $deadlineMs = StoreConnection::READ_DEADLINE_MS): array;

    /**
     * @template T
     * @param \Closure(Sql): T $work its statements run in one transaction, committed when it returns
     * @return T
     */
    public function transaction(\Closure $work): mixed;
}
