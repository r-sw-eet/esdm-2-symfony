<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** The store's statements on this process's own PDO connection (boot, ops, a process without a store server). */
final class PdoSql implements Sql
{
    public function __construct(private readonly StoreConnection $connection, private readonly ?\PDO $transaction = null)
    {
    }

    public function rows(string $sql, array $params = [], int $deadlineMs = StoreConnection::READ_DEADLINE_MS): array
    {
        if ($this->transaction !== null) {
            return self::fetch($this->transaction, $sql, $params);
        }

        return $this->connection->run(static fn (\PDO $pdo): array => self::fetch($pdo, $sql, $params));
    }

    public function transaction(\Closure $work): mixed
    {
        if ($this->transaction !== null) {
            throw new \LogicException('a transaction does not nest');
        }

        return $this->connection->run(function (\PDO $pdo) use ($work): mixed {
            $pdo->beginTransaction();
            $result = $work(new self($this->connection, $pdo));
            $pdo->commit();

            return $result;
        });
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private static function fetch(\PDO $pdo, string $sql, array $params): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
    }
}
