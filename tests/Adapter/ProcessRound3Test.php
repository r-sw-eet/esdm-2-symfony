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
use Esdm\Generator\Tests\Extensions\Fixtures;
use Esdm\Generator\Tests\Extensions\MemoryFeed;
use Esdm\Generator\Tests\Extensions\RecordingBus;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * Process manager rules of the round-3 fix pass on a real MongoDB: an instance's position before its
 * first event, `halted: false` as a live instance, and `ops skip-instance` on a timer halt.
 */
final class ProcessRound3Test extends TestCase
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
        $this->database = (new Client($mongo))->selectDatabase('esdm_r3_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    /** Catches an instance stored at 0 before its first event: event 0 (EventSourcingDB's first) is dropped on retry. */
    public function testAnInstanceThatFailedOnEventZeroAppliesItOnItsRetry(): void
    {
        [$runner, $feed, , $definition, $failing] = $this->runner();
        $store = new MongoProcessStore($this->database);
        $feed->add('library.loan.loan-opened', ['id' => 'once', 'dueAt' => '2030-01-01T00:00:00.000Z'], new \DateTimeImmutable());
        $failing->count = 1;
        $this->ticks($runner, 3);
        $once = $this->doc('once');
        self::assertSame([0, '2030-01-01T00:00:00.000Z', false], [$once['position'], $once['state']['deadline'], isset($once['stepFailures'])], 'a step that failed once applies on the next try');

        [$runner, $feed, , , $failing] = $this->runner('esdm_r3b_' . bin2hex(random_bytes(4)));
        $store = new MongoProcessStore($this->database);
        $feed->add('library.loan.loan-opened', ['id' => 'thrice', 'dueAt' => '2030-01-01T00:00:00.000Z'], new \DateTimeImmutable());
        $failing->count = 3;
        $this->ticks($runner, 4);
        $halted = $this->doc('thrice');
        self::assertSame([-1, 3], [$halted['position'], $halted['halted']['attempts'] ?? null], 'the record a failing first event created has applied nothing');

        self::assertTrue($store->retryInstance($definition->name(), 'thrice'));
        $this->ticks($runner, 2);
        $after = $this->doc('thrice');
        self::assertSame([0, '2030-01-01T00:00:00.000Z', null, false], [$after['position'], $after['state']['deadline'], $after['halted'], $after['parked'] ?? false], 'the retry applies event 0');
    }

    /** Catches an older record at position 0 that halted on event 0: it never applied it, so it reads -1. */
    public function testAnOlderRecordHaltedOnEventZeroReadsAsHavingAppliedNothing(): void
    {
        $this->database->selectCollection('pm_loan_watch')->insertMany([
            ['_id' => 'h0', 'state' => ['id' => 'h0'], 'position' => 0, 'retired' => false, 'retiredAt' => null, 'timers' => [], 'nextDue' => null, 'outbox' => [],
                'halted' => ['error' => 'x', 'command' => null, 'event' => ['id' => '0', 'type' => 'library.loan.loan-opened'], 'attempts' => 3, 'since' => '2026-12-01T00:00:00.000Z'], 'parked' => true],
            ['_id' => 's0', 'state' => ['id' => 's0'], 'position' => 0, 'retired' => false, 'retiredAt' => null, 'timers' => [], 'nextDue' => null, 'outbox' => [], 'halted' => null, 'stepFailures' => 1, 'failingStep' => 'event:0'],
            ['_id' => 'a0', 'state' => ['id' => 'a0'], 'position' => 0, 'retired' => false, 'retiredAt' => null, 'timers' => [], 'nextDue' => null, 'outbox' => [], 'halted' => null],
            ['_id' => 'none', 'state' => ['id' => 'none'], 'retired' => false, 'retiredAt' => null, 'timers' => [], 'nextDue' => null, 'outbox' => [], 'halted' => null],
        ]);
        $store = new MongoProcessStore($this->database);
        self::assertSame([-1, -1, 0, -1], array_map(static fn (string $key): int => $store->load('loan-watch', $key)['position'], ['h0', 's0', 'a0', 'none']), 'read');
        $store->setup('loan-watch');
        $stored = [];
        foreach (['h0', 's0', 'a0'] as $key) {
            $stored[] = $this->doc($key)['position'];
        }
        self::assertSame([-1, -1, 0], $stored, 'setup rewrites the records that never applied event 0');
    }

    /** Catches a cursor stored at -1 before its first event, and a restart that then jumps to the feed's end. */
    public function testACursorHoldsNoPositionBeforeItsFirstSave(): void
    {
        [, $feed, , $definition] = $this->runner();
        $id = ProcessRunner::subscriptionId($definition);
        $cursor = (array) $this->database->selectCollection('subscriptions')->findOne(['_id' => $id]);
        self::assertArrayHasKey('position', $cursor, 'the start is fixed');
        self::assertNull($cursor['position'], 'no position before the first save');

        $feed->add('library.loan.loan-opened', ['id' => 'first', 'dueAt' => '2030-01-01T00:00:00.000Z'], new \DateTimeImmutable());
        $store = new MongoProcessStore($this->database);
        $cursors = new MongoSubscriptions($this->database);
        $quiet = static function (): void {
        };
        $restarted = new ProcessRunner($store, $feed, new RecordingBus(), [$definition], $cursors, $quiet, new FailureRule(new Registry($cursors, $quiet), $quiet));
        $restarted->start();
        $restarted->tick();
        self::assertSame(0, $this->doc('first')['position'] ?? null, 'a restart before the first save still starts at the beginning');
        self::assertSame(0, $cursors->position($id));
    }

    /** Catches `halted: false` read as a halt by a filter: the owed command is never sent, the due timer never fires. */
    public function testAnInstanceStoredWithHaltedFalseIsLive(): void
    {
        [$runner, $feed, $bus] = $this->runner();
        $base = ['state' => ['id' => 'x'], 'position' => 5, 'retired' => false, 'retiredAt' => null, 'timers' => [], 'nextDue' => null, 'halted' => false];
        $past = ProcessRunner::stamp(new \DateTimeImmutable('-1 minute'));
        $this->database->selectCollection('pm_loan_watch')->insertMany([
            ['_id' => 'owes'] + ['outbox' => [['id' => 'loan-watch:owes:5:0', 'command' => 'charge-fine', 'type' => 'library.fine.charge-fine', 'data' => ['id' => 'owes']]]] + $base,
            ['_id' => 'due', 'outbox' => [], 'timers' => ['overdue' => ['armingId' => 'a9', 'due' => $past]], 'nextDue' => $past] + $base,
            ['_id' => 'idle', 'outbox' => []] + $base,
        ]);
        $store = new MongoProcessStore($this->database);
        self::assertSame([], $store->haltedInstances('loan-watch'), 'not listed');
        for ($i = 0; $i < 10; $i++) {
            $feed->add('library.loan.hold-placed', ['id' => 'other' . $i], new \DateTimeImmutable());
        }
        $feed->add('library.loan.loan-renewed', ['id' => 'idle', 'dueAt' => '2030-02-01T00:00:00.000Z'], new \DateTimeImmutable());
        $this->ticks($runner, 3);

        $sent = array_column($bus->sent, 2);
        self::assertContains('loan-watch:owes:5:0', $sent, 'the owed command is sent');
        self::assertArrayNotHasKey('overdue', (array) $this->doc('due')['timers'], 'the due timer fired');
        $idle = $this->doc('idle');
        self::assertSame([10, false, '2030-02-01T00:00:00.000Z'], [$idle['position'], $idle['parked'] ?? false, $idle['state']['deadline']], 'its event applies, not parked');
    }

    /** Catches a skip of a timer halt that leaves the arming: it fires and halts again. */
    public function testSkipInstanceOnATimerHaltDropsThatArming(): void
    {
        $past = ProcessRunner::stamp(new \DateTimeImmutable('-1 minute'));
        $later = '2031-01-01T00:00:00.000Z';
        $this->database->selectCollection('pm_loan_watch')->insertOne([
            '_id' => 'l1', 'state' => ['id' => 'l1'], 'position' => 3, 'retired' => false, 'retiredAt' => null, 'outbox' => [],
            'timers' => ['remind' => ['armingId' => 'a1', 'due' => $past], 'overdue' => ['armingId' => 'a2', 'due' => $later]], 'nextDue' => $past,
            'halted' => ['error' => 'TypeError: no reminder', 'command' => null, 'event' => ['id' => 'a1', 'type' => 'timer:remind'], 'attempts' => 3, 'since' => $past],
            'stepFailures' => 3, 'failingStep' => 'timer:remind:a1',
        ]);
        $store = new MongoProcessStore($this->database);
        self::assertTrue($store->skipInstance('loan-watch', 'l1'));
        $doc = $this->doc('l1');
        self::assertSame([['overdue' => ['armingId' => 'a2', 'due' => $later]], $later, null, false], [$doc['timers'], $doc['nextDue'], $doc['halted'], isset($doc['stepFailures']) || isset($doc['failingStep'])]);
    }

    /**
     * @return array{0: ProcessRunner, 1: MemoryFeed, 2: RecordingBus, 3: ProcessDefinition, 4: \stdClass}
     */
    private function runner(?string $database = null): array
    {
        if ($database !== null) {
            $this->database->drop();
            $this->database = (new Client((string) getenv('ESDM_TEST_MONGO_URL')))->selectDatabase($database, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
        }
        $model = Fixtures::model('library');
        $spec = null;
        foreach ($model->processManagers as $candidate) {
            $spec ??= $candidate;
        }
        $namespace = 'ProcessRound3\\L' . bin2hex(random_bytes(3));
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $spec, $model), $namespace, 'LoanWatchProcess');
        $failing = new \stdClass();
        $failing->count = 0;
        $definition = new FailingSet(new $class(), $failing);
        $feed = new MemoryFeed();
        $bus = new RecordingBus();
        $cursors = new MongoSubscriptions($this->database);
        $quiet = static function (): void {
        };
        $runner = new ProcessRunner(new MongoProcessStore($this->database), $feed, $bus, [$definition], $cursors, $quiet, new FailureRule(new Registry($cursors, $quiet), $quiet), fn (): float => $this->clock);
        $runner->start();

        return [$runner, $feed, $bus, $definition, $failing];
    }

    private function ticks(ProcessRunner $runner, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $runner->tick();
            // past every pause a failed step waits out
            $this->clock += 60_000;
        }
    }

    /** @return array<string, mixed> */
    private function doc(string $key): array
    {
        return (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => $key]);
    }
}

/** A manager whose `set` throws while the counter is above zero, as a reaction with a bad input does. */
final class FailingSet implements ProcessDefinition
{
    public function __construct(private readonly ProcessDefinition $inner, private readonly \stdClass $failing)
    {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function feedTypes(): array
    {
        return $this->inner->feedTypes();
    }

    public function commandTypes(): array
    {
        return $this->inner->commandTypes();
    }

    public function startsWith(string $event): bool
    {
        return $this->inner->startsWith($event);
    }

    public function correlationField(): string
    {
        return $this->inner->correlationField();
    }

    public function initialState(string $key): array
    {
        return $this->inner->initialState($key);
    }

    public function reacts(string $trigger): bool
    {
        return $this->inner->reacts($trigger);
    }

    public function condition(string $trigger, array $state, ?array $event): bool
    {
        return $this->inner->condition($trigger, $state, $event);
    }

    public function set(string $trigger, array $state, ?array $event): array
    {
        if ($this->failing->count-- > 0) {
            throw new \TypeError('dueAt is not a date');
        }

        return $this->inner->set($trigger, $state, $event);
    }

    public function cancelTimers(string $trigger): array
    {
        return $this->inner->cancelTimers($trigger);
    }

    public function setTimers(string $trigger): array
    {
        return $this->inner->setTimers($trigger);
    }

    public function due(string $timer, array $state, \DateTimeImmutable $triggerTime): ?\DateTimeImmutable
    {
        return $this->inner->due($timer, $state, $triggerTime);
    }

    public function emit(string $trigger, array $state, ?array $event): array
    {
        return $this->inner->emit($trigger, $state, $event);
    }

    public function ends(array $state): bool
    {
        return $this->inner->ends($state);
    }
}
