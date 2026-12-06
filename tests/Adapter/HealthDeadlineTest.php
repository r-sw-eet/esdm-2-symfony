<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\StoreConnection;
use App\Shared\Ops\Health;
use App\Shared\Ops\HealthController;
use App\Shared\Ops\StatusBoard;
use Esdm\Generator\Tests\Extensions\Fixtures;
use MongoDB\Client;
use PHPUnit\Framework\TestCase;

/**
 * /health and /health/subscriptions against stores that accept a connection and never answer: each store
 * gets its deadline, so the routes answer in time and name the store as down (family class, 1002 section 3).
 * The routes run where `ESDM_TEST_MONGO_AUTOLOAD` loads the app's own libraries; the wiring check runs everywhere.
 */
final class HealthDeadlineTest extends TestCase
{
    /** @var resource|null */
    private $silent = null;
    private int $port = 0;

    protected function tearDown(): void
    {
        if ($this->silent !== null) {
            fclose($this->silent);
            $this->silent = null;
        }
    }

    /** Catches a health controller whose read store handle is built without the deadline it needs. */
    public function testBothTargetsWireTheReadStoreAddressIntoTheHealthRoutes(): void
    {
        foreach (['esdb', 'postgres'] as $target) {
            $services = Fixtures::files('library', $target)['config/services.yaml'];
            self::assertMatchesRegularExpression('/App\\\\Shared\\\\Ops\\\\HealthController:\s+arguments:\s+\$readStoreUrl: \'%env\(MONGO_URL\)%\'\s+\$readStoreName: \'%env\(MONGO_DB\)%\'/', $services, $target);
        }
    }

    /** Catches /health and /health/subscriptions that wait on a silent store for the driver's own timeouts. */
    public function testTheHealthRoutesAnswerInTimeWhileEveryStoreIsSilent(): void
    {
        $this->loadTheApp();
        $silent = 'postgresql://app:secret@127.0.0.1:' . $this->port . '/app';
        $board = new StatusBoard((new Client('mongodb://127.0.0.1:' . $this->port))->selectDatabase('app'), ['policy_block_on_fee_1'], ['loan']);
        $controller = new HealthController($board, new EventStore(new StoreConnection($silent), 'https://test'), 'mongodb://127.0.0.1:' . $this->port . '/?directConnection=true', 'app');

        $began = microtime(true);
        $health = json_decode((string) $controller->health()->getContent(), true);
        $took = microtime(true) - $began;
        // every store at once under one deadline, as nimbus: within 3 s while every store hangs
        self::assertLessThan(Health::DEADLINE_MS / 1000 + 0.8, $took, 'GET /health');
        self::assertSame(['httpApi' => 'OK', 'eventStore' => 'ERROR', 'readStore' => 'ERROR', 'subscriptions' => 'ERROR', 'processes' => 'ERROR'], $health['status']);

        $began = microtime(true);
        $response = $controller->healthSubscriptions();
        self::assertLessThan(Health::DEADLINE_MS / 1000 + 0.8, microtime(true) - $began, 'GET /health/subscriptions');
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('STORE_UNAVAILABLE', json_decode((string) $response->getContent(), true)['details']['errorCode'] ?? null);
    }

    /** Catches an EventSourcingDB probe that waits on a silent store for the client's own timeout. */
    public function testTheEventSourcingDbProbeGivesUpAtItsDeadline(): void
    {
        $this->loadTheApp();
        $class = 'HealthDeadline\\Esdb\\StoreConnection';
        if (!class_exists($class)) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/runtime/Stores/Esdb/StoreConnection.php');
            Fixtures::load($source, 'HealthDeadline\\Esdb', 'StoreConnection');
        }
        $began = microtime(true);
        self::assertFalse((new $class('http://127.0.0.1:' . $this->port, 'token'))->answers(Health::DEADLINE_MS));
        self::assertLessThan(Health::DEADLINE_MS / 1000 + 0.5, microtime(true) - $began);
    }

    private function loadTheApp(): void
    {
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!class_exists(Client::class) || !class_exists('Symfony\\Component\\HttpFoundation\\JsonResponse') || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('needs the app image: ESDM_TEST_MONGO_AUTOLOAD, the MongoDB driver, Symfony and pdo_pgsql');
        }
        foreach (['StoreConnection', 'EventStore'] as $file) {
            if (!class_exists('App\\Shared\\EventStore\\' . $file, false)) {
                require_once dirname(__DIR__, 2) . '/runtime/Stores/Postgres/' . $file . '.php';
            }
        }
        // a listening socket nobody accepts on: the kernel completes the handshake, nothing ever answers
        $this->silent = stream_socket_server('tcp://127.0.0.1:0') ?: null;
        self::assertNotNull($this->silent);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($this->silent, false), ':'), 1);
    }
}
