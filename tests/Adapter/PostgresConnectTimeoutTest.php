<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\StoreConnection;
use PHPUnit\Framework\TestCase;

/**
 * PG_CONNECT_TIMEOUT_MS (blueprint, 1002 section 11): a server that accepts the connection and never
 * answers the startup gives up after 5 s, below the 10 s read deadline. Runs in the app image (pdo_pgsql).
 */
final class PostgresConnectTimeoutTest extends TestCase
{
    public function testASilentServerFailsTheConnectWithinTheConnectTimeout(): void
    {
        if (!extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('needs pdo_pgsql (the app image)');
        }
        require_once dirname(__DIR__, 2) . '/runtime/Stores/Postgres/StoreConnection.php';
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $connection = new StoreConnection('postgresql://u:p@127.0.0.1:' . $port . '/x');

        $started = microtime(true);
        try {
            $connection->run(static fn (\PDO $pdo): mixed => $pdo->query('SELECT 1'));
            self::fail('a silent server must not connect');
        } catch (\PDOException) {
        }
        $took = microtime(true) - $started;
        self::assertGreaterThan(StoreConnection::PG_CONNECT_TIMEOUT_MS / 1000 - 1, $took);
        self::assertLessThan(StoreConnection::READ_DEADLINE_MS / 1000, $took, 'below the read deadline');
    }
}
