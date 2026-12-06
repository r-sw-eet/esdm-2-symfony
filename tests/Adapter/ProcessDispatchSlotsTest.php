<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Process\MongoProcessStore;
use App\Shared\Process\ProcessDefinition;
use App\Shared\Process\ProcessRunner;
use App\Shared\Subscription\FailureRule;
use App\Shared\Subscription\MongoSubscriptions;
use App\Shared\Subscription\Registry;
use Esdm\Generator\Adapter\Common\ProcessSpec;
use Esdm\Generator\Tests\Extensions\MemoryFeed;
use Esdm\Generator\Tests\Extensions\RecordingBus;
use Esdm\Generator\Tests\Extensions\Fixtures;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * PM dispatches in flight per worker (blueprint process.dispatch, MAX_DISPATCHES 8): instances send at
 * once over forked slots, one instance's commands in order. Runs in the app image (pcntl, real MongoDB).
 */
final class ProcessDispatchSlotsTest extends TestCase
{
    private const T0 = '2026-01-01T00:00:00Z';

    private Database $database;
    private string $log = '';

    protected function setUp(): void
    {
        $mongo = getenv('ESDM_TEST_MONGO_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($mongo) || $mongo === '' || !class_exists(Client::class) || !function_exists('pcntl_fork')) {
            self::markTestSkipped('needs the app image with ESDM_TEST_MONGO_URL and pcntl');
        }
        require_once dirname(__DIR__) . '/Extensions/ProcessTest.php';
        $this->database = (new Client($mongo, [], ['disableClientPersistence' => true]))->selectDatabase('esdm_slots_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'slots');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
        if ($this->log !== '') {
            @unlink($this->log);
        }
    }

    /** Catches a worker that sends one instance at a time: 16 sends of 300 ms took 4.8 s. */
    public function testEightInstancesSendAtOnce(): void
    {
        self::assertSame(8, ProcessRunner::MAX_DISPATCHES);
        $model = Fixtures::model('trials');
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $model->processManagers[0], $model), 'ProcessSlots\\Trials', 'TrialExpiryProcess');
        /** @var ProcessDefinition $definition */
        $definition = new $class();
        $feed = new MemoryFeed();
        $bus = new RecordingBus();
        $log = $this->log;
        $bus->onDispatch = static function (array $payload) use ($log): void {
            usleep(300_000);
            file_put_contents($log, sprintf("%s %.3f\n", (string) ($payload['id'] ?? ''), microtime(true)), FILE_APPEND | LOCK_EX);
        };
        $store = new MongoProcessStore($this->database);
        $cursors = new MongoSubscriptions($this->database);
        $quiet = static function (): void {
        };
        $runner = new ProcessRunner($store, $feed, $bus, [$definition], $cursors, $quiet, new FailureRule(new Registry($cursors, $quiet), $quiet));
        $runner->forkDispatches();
        $runner->start();
        for ($i = 0; $i < 16; $i++) {
            $feed->add('trials.account.trial-started', ['id' => 't' . $i, 'plan' => 'pro', 'paid' => true], new \DateTimeImmutable(self::T0));
        }
        $at = (new \DateTimeImmutable(self::T0))->modify('+1 hour');

        $runner->tick(new \DateTimeImmutable(self::T0));
        $runner->tick(new \DateTimeImmutable(self::T0));
        $began = microtime(true);
        $runner->tick($at);
        while ($runner->dispatching() && microtime(true) - $began < 10) {
            $runner->collect(100);
            $runner->tick($at);
        }
        $took = microtime(true) - $began;

        $sent = file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        self::assertCount(16, $sent, 'every instance sent its command once');
        self::assertLessThan(1.6, $took, 'two rounds of eight slots');
        foreach ($sent as $line) {
            self::assertSame([], $store->load($definition->name(), explode(' ', $line)[0])['outbox'] ?? null, 'the outbox is empty after its send');
        }
    }
}
