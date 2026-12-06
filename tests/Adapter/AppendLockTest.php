<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use PHPUnit\Framework\TestCase;

/**
 * Readers follow `id > cursor`, so the PostgreSQL store's lock must open every append transaction: a
 * lock taken after the id is drawn lets a higher id commit first. scripts/feed-order.php proves it live.
 */
final class AppendLockTest extends TestCase
{
    private static function store(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/runtime/Stores/Postgres/EventStore.php');
    }

    public function testTheLockIsTheFirstStatementOfEveryAppendTransaction(): void
    {
        $store = self::store();
        $appends = preg_split('/->beginTransaction\(\);/', $store) ?: [];
        array_shift($appends);
        self::assertNotEmpty($appends, 'no transaction in the store');
        foreach ($appends as $transaction) {
            $lock = strpos($transaction, 'pg_advisory_xact_lock(');
            $insert = strpos($transaction, 'INSERT INTO eventstore');
            self::assertNotFalse($lock, 'a transaction without the append lock');
            if ($insert !== false) {
                self::assertLessThan($insert, $lock, 'the lock comes after the insert');
            }
        }
    }

    public function testTheHashChainTakesTheSameLockSoItNeverOrdersAgainstTheStore(): void
    {
        self::assertStringContainsString('PERFORM pg_advisory_xact_lock(__LOCK__);', self::store());
        self::assertStringContainsString("str_replace('__LOCK__', (string) self::APPEND_LOCK", self::store());
    }
}
