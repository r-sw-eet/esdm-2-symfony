<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Process\MongoProcessStore;
use App\Shared\Process\ProcessRunner;
use App\Shared\Subscription\FailureRule;
use App\Shared\Subscription\MongoSubscriptions;
use App\Shared\Subscription\Registry;
use Esdm\Generator\Adapter\Common\ProcessSpec;
use Esdm\Generator\Tests\Extensions\Fixtures;
use Esdm\Generator\Tests\Extensions\MemoryFeed;
use Esdm\Generator\Tests\Extensions\RecordingBus;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * The stumbled() count write is a targeted conditional update: a lane that counts a
 * failed step must not overwrite a record another lane advanced while it computed
 * the count (the same lost-update family as the r4 settle).
 */
final class ProcessStumbledGuardTest extends TestCase
{
    private Database $database;
    private float $clock = 0.0;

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
        if (!is_string($mongo) || $mongo === '' || !class_exists(Client::class)) {
            self::markTestSkipped('needs ESDM_TEST_MONGO_URL and the MongoDB driver');
        }
        require_once dirname(__DIR__) . '/Extensions/ProcessTest.php';
        $this->database = (new Client($mongo))->selectDatabase('esdm_sg_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    /**
     * The counting lane loads the record, the main lane applies an event and arms the
     * overdue timer between that load and counted(). The conditional retry keeps the
     * newer record and adds only the count.
     */
    public function testACountWriteDoesNotCoverANewerRecord(): void
    {
        $store = new class ($this->database) extends MongoProcessStore {
            /** @var array<string, mixed>|null */
            private ?array $meanwhile = null;

            /** @param array<string, mixed> $instance */
            public function armMeanwhile(array $instance): void
            {
                $this->meanwhile = $instance;
            }

            public function counted(string $manager, string $key, string $step, string $counter, int $count, bool $halt, ?array $haltRecord, ?array $inboxEntry, ?array $fallbackDoc = null): bool
            {
                // the other lane's write lands between the counting lane's load and its targeted write
                if ($this->meanwhile !== null && $this->meanwhile['key'] === $key) {
                    $meanwhile = $this->meanwhile;
                    $this->meanwhile = null;
                    parent::save($manager, $meanwhile);
                }
                return parent::counted($manager, $key, $step, $counter, $count, $halt, $haltRecord, $inboxEntry, $fallbackDoc);
            }
        };
        [$runner, , , $definition] = $this->runner($store);
        $store->setup('loan-watch');

        $opened = [
            'key' => 'r5guard', 'state' => ['id' => 'r5guard', 'deadline' => '2030-01-08T17:00:00.000Z'], 'position' => 10,
            'retired' => false, 'retiredAt' => null, 'timers' => [], 'outbox' => [
                ['id' => 'loan-watch:r5guard:10:0', 'command' => 'remind-borrower', 'payload' => ['id' => 'r5guard']],
            ], 'inbox' => [],
        ];
        $store->save('loan-watch', $opened);

        // what the main lane wrote while the counting lane was in flight: an event applied, a timer armed
        $meanwhile = $opened;
        $meanwhile['position'] = 25;
        $meanwhile['timers'] = ['overdue' => ['armingId' => 'a-r5', 'due' => '2030-01-08T17:00:00.000Z']];
        $store->armMeanwhile($meanwhile);

        $reflected = new \ReflectionMethod($runner, 'stumbled');
        $reflected->setAccessible(true);
        $halted = $reflected->invoke(
            $runner,
            $definition,
            'r5guard',
            'command:loan-watch:r5guard:10:0',
            'loan-watch:r5guard:10:0',
            new \RuntimeException('send failed'),
            null,
        );

        self::assertFalse($halted, 'one counted failure does not halt');
        $after = $store->load('loan-watch', 'r5guard');
        self::assertSame(25, $after['position'], 'the position another writer applied still stands');
        self::assertArrayHasKey('overdue', $after['timers'] ?? [], 'the timer another writer armed still stands');
        self::assertSame(1, (int) ($after['failures']['count'] ?? 0), 'the count landed on the fresh record');
    }

    /** @return array{0: ProcessRunner, 1: MemoryFeed, 2: RecordingBus, 3: \App\Shared\Process\ProcessDefinition} */
    private function runner(MongoProcessStore $withStore): array
    {
        $model = Fixtures::model('library');
        $spec = null;
        foreach ($model->processManagers as $candidate) {
            $spec ??= $candidate;
        }
        $namespace = 'ProcessStumbledGuard\\L' . bin2hex(random_bytes(3));
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $spec, $model), $namespace, 'LoanWatchProcess');
        $definition = new $class();
        $feed = new MemoryFeed();
        $bus = new RecordingBus();
        $cursors = new MongoSubscriptions($this->database);
        $quiet = static function (): void {
        };
        $runner = new ProcessRunner($withStore, $feed, $bus, [$definition], $cursors, $quiet, new FailureRule(new Registry($cursors, $quiet), $quiet), fn (): float => $this->clock);
        $runner->start();

        return [$runner, $feed, $bus, $definition];
    }
}
