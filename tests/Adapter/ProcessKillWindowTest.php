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
 * The kill-window rules of the r4 exactly-once fix: a lane that sent an outbox command must
 * remove it alone; a whole-record write back races the reactions arming timers on the same
 * instance and drops them (the r4 loss: the armed overdue timer vanished between the apply and
 * the settle, so the loan never turned overdue and no halt said why).
 */
final class ProcessKillWindowTest extends TestCase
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
        $this->database = (new Client($mongo))->selectDatabase('esdm_kw_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    /**
     * The r4 interleave: the dispatch lane loaded the instance (outbox holding remind-borrower),
     * the reminder went out, and its own event came back on the feed while the lane was still
     * finishing: the main lane applied it and armed the overdue timer. The dispatch lane's
     * completion must not write the whole record it loaded before that.
     */
    public function testALaneThatSentACommandKeepsWhatAnotherWriterArmedMeanwhile(): void
    {
        [$runner, , $bus, $definition] = $this->runner();
        $store = new MongoProcessStore($this->database);
        $store->setup('loan-watch');

        $opened = [
            'key' => 'r4race', 'state' => ['id' => 'r4race', 'deadline' => '2030-01-08T17:00:00.000Z'], 'position' => 10,
            'retired' => false, 'retiredAt' => null, 'timers' => [], 'outbox' => [
                ['id' => 'loan-watch:r4race:10:0', 'command' => 'remind-borrower', 'payload' => ['id' => 'r4race']],
            ], 'inbox' => [],
        ];
        $store->save('loan-watch', $opened);

        // what the reminder's own return trip did while the dispatch lane was in flight
        $bus->onDispatch = function () use ($store, $opened): void {
            $meanwhile = $opened;
            $meanwhile['position'] = 25;
            $meanwhile['timers'] = ['overdue' => ['armingId' => 'a-r4', 'due' => '2030-01-08T17:00:00.000Z']];
            $store->save('loan-watch', $meanwhile);
        };

        $this->ticks($runner, 3);

        $after = $store->load('loan-watch', 'r4race');
        self::assertSame([], array_values(array_map(static fn (array $c): string => $c['id'], $after['outbox'] ?? [])), 'the sent command left the outbox');
        self::assertArrayHasKey('overdue', $after['timers'] ?? [], 'the timer another writer armed between the load and the send still stands (the r4 loss)');
        self::assertSame(25, $after['position'], 'the position another writer applied still stands');
    }

    /** A whole-record save must also survive the store round trip unchanged (the shape fix holds). */
    public function testTheOutOfOrderSendEndsOnlyItsOwnCount(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup('loan-watch');
        $instance = [
            'key' => 'r4count', 'state' => ['id' => 'r4count'], 'position' => 3, 'retired' => false, 'retiredAt' => null,
            'timers' => [], 'outbox' => [
                ['id' => 'c-head', 'command' => 'mark-loan-overdue', 'payload' => ['id' => 'r4count']],
                ['id' => 'c-next', 'command' => 'charge-fine', 'payload' => ['id' => 'r4count']],
            ], 'inbox' => [],
            'failures' => ['step' => 'command:c-head', 'count' => 2],
        ];
        $store->save('loan-watch', $instance);
        $store->sent('loan-watch', 'r4count', 'c-head');

        $after = $store->load('loan-watch', 'r4count');
        self::assertSame(['c-next'], array_values(array_map(static fn (array $c): string => $c['id'], $after['outbox'])), 'only the head left');
        self::assertArrayNotHasKey('failures', $after, 'the count of the sent head is gone');
    }

    /** @return array{0: ProcessRunner, 1: MemoryFeed, 2: RecordingBus, 3: \App\Shared\Process\ProcessDefinition} */
    private function runner(): array
    {
        $model = Fixtures::model('library');
        $spec = null;
        foreach ($model->processManagers as $candidate) {
            $spec ??= $candidate;
        }
        $namespace = 'ProcessKillWindow\\L' . bin2hex(random_bytes(3));
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $spec, $model), $namespace, 'LoanWatchProcess');
        $definition = new $class();
        $feed = new MemoryFeed();
        $bus = new RecordingBus();
        $cursors = new MongoSubscriptions($this->database);
        $quiet = static function (): void {
        };
        $runner = new ProcessRunner(new MongoProcessStore($this->database), $feed, $bus, [$definition], $cursors, $quiet, new FailureRule(new Registry($cursors, $quiet), $quiet), fn (): float => $this->clock);
        $runner->start();

        return [$runner, $feed, $bus, $definition];
    }

    private function ticks(ProcessRunner $runner, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $runner->tick();
            $this->clock += 60_000;
        }
    }

    /** @return array<string, mixed> */
    private function doc(string $key): array
    {
        return (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => $key]);
    }
}
