<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Amp\Postgres\PostgresExecutor;

/** The statements of one connection or transaction of the pool. */
final class ExecutorSql implements Sql
{
    public function __construct(private readonly PostgresExecutor $executor)
    {
    }

    public function rows(string $sql, array $params = [], int $deadlineMs = StoreConnection::READ_DEADLINE_MS): array
    {
        $rows = [];
        foreach ($params === [] ? $this->executor->query($sql) : $this->executor->execute($sql, $params) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function transaction(\Closure $work): mixed
    {
        throw new \LogicException('a transaction does not nest');
    }
}
