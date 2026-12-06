<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\StoreConnection;
use App\Shared\Subscription\Failure;
use PHPUnit\Framework\TestCase;

/**
 * A feed read on PostgreSQL gives up after the family's read deadline (10 s, as nimbus) and counts as
 * transient, so the feed shows `retrying` instead of waiting for ever on a store that does not answer.
 * Runs in the app image against a real PostgreSQL (`ESDM_TEST_PG_URL`); skipped elsewhere.
 */
final class PostgresReadDeadlineTest extends TestCase
{
    /** Catches a feed read without a deadline: it waits as long as the table stays locked. */
    public function testAFeedReadThatGetsNoAnswerEndsAsTransientAtTheDeadline(): void
    {
        $url = getenv('ESDM_TEST_PG_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (!is_string($url) || $url === '' || !is_string($autoload) || $autoload === '' || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('needs the app image and ESDM_TEST_PG_URL');
        }
        if (!class_exists(StoreConnection::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        $store = new EventStore(new StoreConnection($url), 'https://test');
        $store->setup();

        // another session holds the table for 20 s, longer than the deadline
        $parts = (array) parse_url($url);
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], (int) ($parts['port'] ?? 5432), ltrim((string) $parts['path'], '/'));
        $locker = proc_open([PHP_BINARY, '-r', '$p = new PDO(' . var_export($dsn, true) . ', ' . var_export((string) $parts['user'], true) . ', ' . var_export((string) ($parts['pass'] ?? ''), true) . '); $p->beginTransaction(); $p->exec("LOCK TABLE eventstore IN ACCESS EXCLUSIVE MODE"); echo "locked\n"; sleep(20);'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($locker);
        self::assertSame("locked\n", fgets($pipes[1]));

        $began = microtime(true);
        $error = null;
        try {
            $store->after(-1, 10);
        } catch (\Throwable $e) {
            $error = $e;
        }
        $took = microtime(true) - $began;
        proc_terminate($locker);
        proc_close($locker);

        self::assertNotNull($error, sprintf('the read answered after %.1f s', $took));
        self::assertSame(Failure::TRANSIENT, Failure::classify($error), Failure::describe($error));
        self::assertGreaterThan(StoreConnection::READ_DEADLINE_MS / 1000 - 0.5, $took);
        self::assertLessThan(StoreConnection::READ_DEADLINE_MS / 1000 + 2.0, $took);
        self::assertSame([], $store->after(PHP_INT_MAX - 1, 10), 'the next read works on the same store');
    }
}
