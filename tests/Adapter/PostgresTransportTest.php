<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Subscription\Failure;
use PHPUnit\Framework\TestCase;

/**
 * R6-7 on PostgreSQL: the driver's own transport failure is an outage whatever its text; a TLS failure counts.
 * Runs in the app image (`ESDM_TEST_MONGO_AUTOLOAD` loads the driver); skipped elsewhere.
 */
final class PostgresTransportTest extends TestCase
{
    public function testR6_7TheDriversTransportFailureIsAnOutageAndTlsCounts(): void
    {
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists('Amp\\Sql\\SqlConnectionException')) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!class_exists('Amp\\Sql\\SqlConnectionException')) {
            self::markTestSkipped('needs the app image: ESDM_TEST_MONGO_AUTOLOAD');
        }
        $transport = static fn (string $text): \Throwable => new \Amp\Sql\SqlConnectionException($text);

        self::assertTrue(Failure::isTransient($transport('The connection closed during the operation')));
        self::assertTrue(Failure::isTransient($transport('a driver text no list knows')), 'judged by what failed, not by its words');
        self::assertTrue(Failure::isTransient(new \RuntimeException('wrapped', 0, $transport('lost'))));
        self::assertFalse(Failure::isTransient($transport('SSL error: certificate verify failed')), 'a TLS failure counts');
        self::assertFalse(Failure::isTransient($transport('SSL error: wrong version number')), 'so does an unsupported TLS version');
        // a peer that closes or resets the established TLS connection is a transport close
        self::assertTrue(Failure::isTransient($transport('SSL SYSCALL error: EOF detected')));
        self::assertTrue(Failure::isTransient($transport('SSL error: unexpected eof while reading')));
        self::assertTrue(Failure::isTransient($transport('SSL connection has been closed unexpectedly')));
    }
}
