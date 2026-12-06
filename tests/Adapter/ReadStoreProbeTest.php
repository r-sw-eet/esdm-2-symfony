<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\StoreConnection;
use App\Shared\Ops\BootRefused;
use App\Shared\Ops\HealthController;
use App\Shared\Ops\StatusBoard;
use MongoDB\Client;
use PHPUnit\Framework\TestCase;

/**
 * The read store is probed with a call that needs the credential (1001 M16): `listCollections` on the
 * app's database, at boot and in /health. A ping answers without one. Runs in the app image against a
 * MongoDB with authentication (`ESDM_TEST_MONGO_AUTH_HOST`, user root, password t); skipped elsewhere.
 */
final class ReadStoreProbeTest extends TestCase
{
    private string $host = '';

    protected function setUp(): void
    {
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        $host = getenv('ESDM_TEST_MONGO_AUTH_HOST');
        $pg = getenv('ESDM_TEST_PG_URL');
        if (!is_string($host) || $host === '' || !is_string($pg) || $pg === '' || !class_exists(Client::class) || !class_exists('App\\Shared\\Console\\BootCommand')) {
            self::markTestSkipped('needs the app image, ESDM_TEST_MONGO_AUTH_HOST and ESDM_TEST_PG_URL');
        }
        $this->host = $host;
    }

    /** Catches a boot probe that pings: an anonymous or wrongly authenticated read store would pass the boot. */
    public function testTheBootProbeRefusesAReadStoreThatDoesNotTakeTheCredential(): void
    {
        $probe = function (string $url): ?string {
            $database = (new Client($url, ['serverSelectionTimeoutMS' => 3000]))->selectDatabase('app');
            try {
                \App\Shared\Console\BootCommand::probeStores(new EventStore(new StoreConnection((string) getenv('ESDM_TEST_PG_URL')), 'https://test'), $database, static fn (string $line) => null);

                return null;
            } catch (BootRefused $e) {
                return $e->getMessage();
            }
        };

        self::assertStringContainsString('the read store', (string) $probe('mongodb://' . $this->host . ':27017'), 'anonymous');
        self::assertStringContainsString('the read store', (string) $probe('mongodb://root:wrong@' . $this->host . ':27017'), 'wrong password');
        self::assertNull($probe('mongodb://root:t@' . $this->host . ':27017'), 'the right credential');
    }

    /** Catches a /health that pings the read store and shows OK for a store the app cannot read. */
    public function testHealthShowsTheReadStoreDownWhenItRefusesTheCredential(): void
    {
        $status = function (string $url): string {
            $board = new StatusBoard((new Client($url))->selectDatabase('app'), [], []);
            $controller = new HealthController($board, new EventStore(new StoreConnection((string) getenv('ESDM_TEST_PG_URL')), 'https://test'), $url, 'app');

            return json_decode((string) $controller->health()->getContent(), true)['status']['readStore'];
        };

        self::assertSame('ERROR', $status('mongodb://' . $this->host . ':27017'), 'anonymous');
        self::assertSame('OK', $status('mongodb://root:t@' . $this->host . ':27017'), 'the right credential');
    }
}
