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
 * A step commit from the feed or the timer lane writes only its own fields in one guarded update and
 * only appends to the outbox (the converse of the kill-window rule): a whole-record write from a stale
 * read drops a command another step queued, resends one the dispatch lane already removed, or lifts a halt.
 */
final class ProcessStepCommitTest extends TestCase
{
    private const MANAGER = 'loan-watch';

    private Database $database;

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
        $this->database = (new Client($mongo))->selectDatabase('esdm_sc_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    /**
     * Between the feed lane's read and its commit, the dispatch lane sent the queued reminder and
     * another worker applied an earlier event that queued a command of its own.
     */
    public function testAStaleEventStepNeitherDropsAQueuedCommandNorResendsAFlushedOne(): void
    {
        $store = $this->interleaving();
        [$runner, $feed, $bus] = $this->runner($store);
        $store->save(self::MANAGER, $this->instance('r6', 1, [['id' => 'flushed', 'command' => 'remind-borrower', 'payload' => ['id' => 'r6']]]));
        $this->fillers($feed, 3);
        $feed->add('library.loan.loan-overdue', ['id' => 'r6'], new \DateTimeImmutable());

        $store->on = 'r6';
        $store->meanwhile = function (MongoProcessStore $writer): void {
            $writer->sent(self::MANAGER, 'r6', 'flushed');
            $this->otherStep('r6', 2, [], 'queued');
        };
        $runner->tick();

        $sent = array_column($bus->sent, 2);
        self::assertNotContains('flushed', $sent, 'the command the dispatch lane already sent is not sent again');
        self::assertContains('queued', $sent, 'the command the other step queued is not dropped');
        self::assertContains(ProcessRunner::outboxId(self::MANAGER, 'r6', '3', 0), $sent, 'this step\'s own command goes out');
        self::assertSame(3, $this->doc('r6')['position']);
    }

    /** An operator or the failure handler halted the instance between the feed lane's read and its commit. */
    public function testAStaleEventStepDoesNotLiftAHalt(): void
    {
        $store = $this->interleaving();
        [$runner, $feed] = $this->runner($store);
        $store->save(self::MANAGER, $this->instance('r6h', 1, []));
        $this->fillers($feed, 3);
        $feed->add('library.loan.loan-overdue', ['id' => 'r6h'], new \DateTimeImmutable());

        $store->on = 'r6h';
        $store->meanwhile = function (): void {
            $this->database->selectCollection('pm_loan_watch')->updateOne(['_id' => 'r6h'], ['$set' => ['halted' => [
                'error' => 'halted meanwhile', 'command' => null, 'event' => ['id' => '2', 'type' => 'library.loan.loan-renewed'], 'attempts' => 3, 'since' => '2026-12-06T00:00:00.000Z',
            ]]]);
        };
        $runner->tick();

        $doc = $this->doc('r6h');
        self::assertSame('halted meanwhile', $doc['halted']['error'] ?? null, 'the halt still stands');
        self::assertSame(1, $doc['position'], 'the halted instance applied nothing');
        self::assertTrue($doc['parked'] ?? false, 'the event waits in its inbox');
    }

    /**
     * Between the timer lane's read and its commit, another worker applied a renewal that cancelled the
     * overdue timer and queued a command. The stale firing must not land.
     */
    public function testAStaleTimerStepFiresNothing(): void
    {
        $store = $this->interleaving();
        [$runner, , $bus] = $this->runner($store);
        $instance = $this->instance('r6t', 1, []);
        $instance['timers'] = ['overdue' => ['armingId' => 'a-r6', 'due' => '2020-01-01T00:00:00.000Z']];
        $store->save(self::MANAGER, $instance);

        $store->on = 'r6t';
        $store->meanwhile = function (): void {
            $this->otherStep('r6t', 2, ['remind' => ['armingId' => 'a-r6b', 'due' => '2030-01-01T00:00:00.000Z']], 'queued');
        };
        $runner->tick();

        $commands = array_column($bus->sent, 0);
        self::assertNotContains('mark-loan-overdue', $commands, 'the cancelled timer does not fire from the stale read');
        self::assertContains('queued', array_column($bus->sent, 2), 'the command the other worker queued is not dropped');
        $doc = $this->doc('r6t');
        self::assertSame([2, ['remind']], [$doc['position'], array_keys((array) $doc['timers'])], 'the other worker\'s position and timers stand');
    }

    /** The store's guards themselves: a lower event, a moved timer base and a halt all miss. */
    public function testTheGuardsMissOnAStaleBase(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup(self::MANAGER);
        $armed = $this->instance('g', 5, []);
        $armed['timers'] = ['remind' => ['armingId' => 'a-g', 'due' => '2020-01-01T00:00:00.000Z']];
        self::assertTrue($store->stepped(self::MANAGER, $armed, [['id' => 'c5', 'command' => 'remind-borrower', 'payload' => []]], 5), 'a first event creates the record');
        self::assertFalse($store->stepped(self::MANAGER, $armed, [['id' => 'c5', 'command' => 'remind-borrower', 'payload' => []]], 5), 'a redelivery is a duplicate key, not a second append');
        self::assertFalse($store->fired(self::MANAGER, $this->instance('g', 4, []), [], 4, 'remind', 'a-g'), 'a timer computed from an older position misses');
        self::assertFalse($store->fired(self::MANAGER, $this->instance('g', 5, []), [], 5, 'remind', 'a-other'), 'a firing of an arming no longer armed misses');
        self::assertTrue($store->fired(self::MANAGER, $this->instance('g', 5, []), [['id' => 't5', 'command' => 'remind-borrower', 'payload' => []]], 5, 'remind', 'a-g'));
        self::assertSame(['c5', 't5'], array_column($this->doc('g')['outbox'], 'id'), 'the outbox only grew');
    }

    /** R6-2f: a record stored without `position` reads as NO_POSITION; its due timer fires once, never stranded. */
    public function testR6_2fATimerOnARecordWithoutAPositionFiresOnce(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup(self::MANAGER);
        [$runner, , $bus] = $this->runner($store);
        $this->database->selectCollection('pm_loan_watch')->insertOne([
            '_id' => 'np', 'state' => ['id' => 'np', 'readerId' => 'reader-1', 'deadline' => '2030-01-08T17:00:00.000Z'], 'retired' => false, 'retiredAt' => null,
            'timers' => ['overdue' => ['armingId' => 'a-np', 'due' => '2020-01-01T00:00:00.000Z']], 'nextDue' => '2020-01-01T00:00:00.000Z', 'outbox' => [], 'halted' => null,
        ]);
        self::assertArrayNotHasKey('position', $this->doc('np'));

        $runner->tick();
        $runner->tick();

        $doc = $this->doc('np');
        self::assertSame([], array_keys((array) $doc['timers']), 'the timer fired and is gone, not stranded');
        self::assertCount(1, array_filter($bus->sent, static fn (array $s): bool => $s[0] === 'mark-loan-overdue'), 'its command went out once: ' . json_encode($bus->sent));
    }

    /**
     * Two workers fire the same due timer from the same view: a firing leaves the position as it is,
     * so only the arming tells them apart, and the second must miss.
     */
    public function testTwoWorkersFiringOneTimerQueueItsCommandOnce(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup(self::MANAGER);
        $armed = $this->instance('tw', 5, []);
        $armed['timers'] = ['overdue' => ['armingId' => 'a-tw', 'due' => '2020-01-01T00:00:00.000Z']];
        $store->save(self::MANAGER, $armed);
        $fired = $this->instance('tw', 5, []);
        $command = [['id' => 'c-tw', 'command' => 'mark-loan-overdue', 'payload' => ['id' => 'tw']]];

        self::assertTrue($store->fired(self::MANAGER, $fired, $command, 5, 'overdue', 'a-tw'), 'the first firing lands');
        self::assertFalse($store->fired(self::MANAGER, $fired, $command, 5, 'overdue', 'a-tw'), 'the second firing of the same arming misses');
        self::assertSame(['c-tw'], array_column($this->doc('tw')['outbox'], 'id'), 'the command is queued once');
    }

    /** A guarded commit that keeps losing races retries COMMIT_RACES times, then fails transient: never counted, never a halt. */
    public function testAnEventWhoseCommitKeepsMissingIsTransientAndNeverCounted(): void
    {
        $store = new MissingProcessStore($this->database);
        $store->setup(self::MANAGER);
        [$runner, $feed, , $rule] = $this->runner($store);
        $feed->add('library.loan.loan-opened', ['id' => 'm1', 'copyId' => 'c1', 'readerId' => 'reader-1', 'remindAt' => '2030-01-01T00:00:00.000Z', 'dueAt' => '2030-01-08T00:00:00.000Z'], new \DateTimeImmutable());

        $runner->tick();

        self::assertSame(16, $store->misses, 'the event is read and reapplied COMMIT_RACES times');
        $status = $rule->registry()->status(ProcessRunner::subscriptionIdOf(self::MANAGER));
        self::assertSame(0, $status['attempts'] ?? null, 'a lost race counts nothing toward the halt');
        self::assertNotNull($status['transientSince'] ?? null, 'it is reported as transient');
        self::assertSame(16, ProcessRunner::COMMIT_RACES);
    }

    /** A strike that does not halt writes its count only; a legacy live mark `halted: false` stays as stored. */
    public function testAStrikeLeavesALegacyLiveMarkAsStored(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup(self::MANAGER);
        $store->save(self::MANAGER, $this->instance('lg', 3, []));
        $this->database->selectCollection('pm_loan_watch')->updateOne(['_id' => 'lg'], ['$set' => ['halted' => false]]);

        self::assertTrue($store->counted(self::MANAGER, 'lg', 'event:7', 'stepFailures', 1, false, null, null));

        $doc = $this->doc('lg');
        self::assertFalse($doc['halted'], 'the strike lane does not rewrite the live mark');
        self::assertSame([1, 'event:7'], [$doc['stepFailures'], $doc['failingStep']]);
    }

    /** A timer step whose guarded commit misses went nowhere, so it does not clear the count of its failures. */
    public function testAStaleTimerStepDoesNotForgiveTheCount(): void
    {
        $store = $this->interleaving();
        [$runner] = $this->runner($store);
        $instance = $this->instance('r6f', 1, []);
        $instance['timers'] = ['overdue' => ['armingId' => 'a-r6f', 'due' => '2020-01-01T00:00:00.000Z']];
        $instance['stepFailures'] = ['step' => 'timer:overdue:a-r6f', 'count' => 1];
        $store->save(self::MANAGER, $instance);

        $store->on = 'r6f';
        $store->meanwhile = function (): void {
            $this->otherStep('r6f', 2, [], 'queued');
        };
        $runner->tick();

        $doc = $this->doc('r6f');
        self::assertSame([1, 'timer:overdue:a-r6f'], [$doc['stepFailures'] ?? null, $doc['failingStep'] ?? null], 'the count stays until the step goes through');
    }

    /** An operator lifted the halt between the feed lane's read and its park: parking writes the inbox and the mark only. */
    public function testAStaleParkDoesNotRestoreALiftedHalt(): void
    {
        $store = $this->interleaving();
        [$runner, $feed] = $this->runner($store);
        $store->save(self::MANAGER, $this->instance('r6p', 1, []));
        $this->halt('r6p');
        $this->fillers($feed, 3);
        $feed->add('library.loan.hold-placed', ['id' => 'r6p', 'heldFor' => 'reader-9'], new \DateTimeImmutable());

        $store->on = 'r6p';
        $store->meanwhile = static function (MongoProcessStore $writer): void {
            $writer->retryInstance(self::MANAGER, 'r6p');
        };
        $runner->tick();

        $doc = $this->doc('r6p');
        self::assertNull($doc['halted'], 'the lifted halt is not written back');
        self::assertTrue($doc['parked'] ?? false, 'the event waits in the inbox');
        $runner->tick();
        $doc = $this->doc('r6p');
        self::assertSame([3, 'reader-9'], [$doc['position'], $doc['state']['heldFor'] ?? null], 'the replay applied it');
        self::assertArrayNotHasKey('parked', $doc);
    }

    /** The feed lane parked an event on the halted instance between the operator's read and its repair. */
    public function testARepairKeepsAnEventParkedMeanwhile(): void
    {
        $store = $this->interleaving();
        $store->save(self::MANAGER, $this->instance('r6r', 1, []));
        $this->halt('r6r');

        $store->on = 'r6r';
        $store->meanwhile = function (): void {
            $entry = ['position' => 4, 'type' => 'library.loan.hold-placed', 'name' => 'hold-placed', 'data' => ['id' => 'r6r', 'heldFor' => 'x'], 'time' => '2026-12-06T00:00:00.000Z'];
            $this->database->selectCollection('pm_loan_watch_inbox')->insertOne(['_id' => 'r6r:4', 'instance' => 'r6r', 'position' => 4, 'event' => $entry]);
            $this->database->selectCollection('pm_loan_watch')->updateOne(['_id' => 'r6r'], ['$set' => ['parked' => true]]);
        };
        self::assertTrue($store->retryInstance(self::MANAGER, 'r6r'));

        $doc = $this->doc('r6r');
        self::assertNull($doc['halted']);
        self::assertTrue($doc['parked'] ?? false, 'the event parked meanwhile is still marked for the replay');
        self::assertFalse($store->retryInstance(self::MANAGER, 'r6r'), 'a second repair of the same halt changes nothing');
    }

    /** R6-3: the feed lane parked an event between the unpark's empty-inbox count and its unset of the mark. */
    public function testAParkBetweenTheUnparkCountAndItsUnsetStaysMarked(): void
    {
        $store = $this->racingUnset('r6u', 5);
        $store->save(self::MANAGER, $this->instance('r6u', 3, []));
        $store->park(self::MANAGER, 'r6u', $this->parkedEntry('r6u', 4));

        $store->unpark(self::MANAGER, 'r6u', 4);

        self::assertSame(['r6u:5'], array_column($this->database->selectCollection('pm_loan_watch_inbox')->find(['instance' => 'r6u'])->toArray(), '_id'));
        self::assertTrue($this->doc('r6u')['parked'] ?? false, 'the event parked meanwhile keeps its mark, so the replay finds it');
        self::assertSame(['r6u'], array_column($store->replaying(self::MANAGER, 10), 'key'));
    }

    /** R6-3: the same race on an operator skip, which clears the mark when the skipped event was the last one parked. */
    public function testAParkBetweenTheSkipCountAndItsUnsetStaysMarked(): void
    {
        $store = $this->racingUnset('r6k', 5);
        $store->save(self::MANAGER, $this->instance('r6k', 3, []));
        $store->park(self::MANAGER, 'r6k', $this->parkedEntry('r6k', 4));
        $this->database->selectCollection('pm_loan_watch')->updateOne(['_id' => 'r6k'], ['$set' => ['halted' => [
            'error' => 'refused', 'command' => null, 'event' => ['id' => '4', 'type' => 'library.loan.hold-placed'], 'attempts' => 3, 'since' => '2026-12-06T00:00:00.000Z',
        ]]]);

        self::assertTrue($store->skipInstance(self::MANAGER, 'r6k'));

        $doc = $this->doc('r6k');
        self::assertNull($doc['halted']);
        self::assertTrue($doc['parked'] ?? false, 'the event parked meanwhile keeps its mark');
    }

    /**
     * A store on its own client that, just before it sends the update unsetting `parked` on $key, lets the feed
     * lane park event $position through another client: after the empty count, before the unset lands.
     */
    private function racingUnset(string $key, int $position): MongoProcessStore
    {
        $url = (string) getenv('ESDM_TEST_MONGO_URL');
        $client = new Client($url, ['appname' => 'unpark-race-' . bin2hex(random_bytes(3))]);
        $store = new MongoProcessStore($client->selectDatabase($this->database->getDatabaseName(), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]));
        $store->setup(self::MANAGER);
        $feed = new MongoProcessStore($this->database);
        $meanwhile = function () use ($feed, $key, $position): void {
            $feed->park(self::MANAGER, $key, $this->parkedEntry($key, $position));
        };
        // anonymous, so the suite still loads where the driver extension is missing
        $client->addSubscriber(new class ($key, $meanwhile) implements \MongoDB\Driver\Monitoring\CommandSubscriber {
            public function __construct(private readonly string $key, private ?\Closure $meanwhile)
            {
            }

            public function commandStarted(\MongoDB\Driver\Monitoring\CommandStartedEvent $event): void
            {
                if ($this->meanwhile === null || $event->getCommandName() !== 'update') {
                    return;
                }
                foreach ((array) ($event->getCommand()->updates ?? []) as $update) {
                    $unset = (array) (((array) ($update->u ?? []))['$unset'] ?? []);
                    $id = ((array) ($update->q ?? []))['_id'] ?? null;
                    if ($id === $this->key && array_key_exists('parked', $unset)) {
                        $other = $this->meanwhile;
                        $this->meanwhile = null;
                        $other();
                    }
                }
            }

            public function commandSucceeded(\MongoDB\Driver\Monitoring\CommandSucceededEvent $event): void
            {
            }

            public function commandFailed(\MongoDB\Driver\Monitoring\CommandFailedEvent $event): void
            {
            }
        });

        return $store;
    }

    /** @return array<string, mixed> */
    private function parkedEntry(string $key, int $position): array
    {
        return ['position' => $position, 'type' => 'library.loan.hold-placed', 'name' => 'hold-placed', 'data' => ['id' => $key, 'heldFor' => 'x'], 'time' => '2026-12-06T00:00:00.000Z'];
    }

    /** Halts the instance on an event, as the failure handler's third strike writes it. */
    private function halt(string $key): void
    {
        $this->database->selectCollection('pm_loan_watch')->updateOne(['_id' => $key], ['$set' => ['halted' => [
            'error' => 'refused', 'command' => null, 'event' => ['id' => '1', 'type' => 'library.loan.loan-renewed'], 'attempts' => 3, 'since' => '2026-12-06T00:00:00.000Z',
        ]]]);
    }

    private function interleaving(): InterleavingProcessStore
    {
        $store = new InterleavingProcessStore($this->database);
        $store->setup(self::MANAGER);

        return $store;
    }

    /**
     * What another worker's step wrote meanwhile, straight to the collection: a later position, its timers,
     * one more queued command.
     *
     * @param array<string, mixed> $timers
     */
    private function otherStep(string $key, int $position, array $timers, string $commandId): void
    {
        $this->database->selectCollection('pm_loan_watch')->updateOne(['_id' => $key], [
            '$set' => ['position' => $position, 'timers' => (object) $timers, 'nextDue' => $timers === [] ? null : min(array_column($timers, 'due'))],
            '$push' => ['outbox' => ['id' => $commandId, 'command' => 'remind-borrower', 'type' => 'remind-borrower', 'data' => ['id' => $key]]],
        ]);
    }

    /**
     * @param list<array<string, mixed>> $outbox
     * @return array<string, mixed>
     */
    private function instance(string $key, int $position, array $outbox): array
    {
        return [
            'key' => $key, 'state' => ['id' => $key, 'readerId' => 'reader-1', 'deadline' => '2030-01-08T17:00:00.000Z'], 'position' => $position,
            'retired' => false, 'retiredAt' => null, 'timers' => [], 'outbox' => $outbox, 'inbox' => [],
        ];
    }

    private function fillers(MemoryFeed $feed, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $feed->add('library.loan.hold-placed', ['id' => 'filler' . $i, 'heldFor' => 'x'], new \DateTimeImmutable());
        }
    }

    /** @return array{0: ProcessRunner, 1: MemoryFeed, 2: RecordingBus, 3: FailureRule} */
    private function runner(MongoProcessStore $store): array
    {
        $model = Fixtures::model('library');
        $spec = null;
        foreach ($model->processManagers as $candidate) {
            $spec ??= $candidate;
        }
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $spec, $model), 'ProcessStepCommit\\L' . bin2hex(random_bytes(3)), 'LoanWatchProcess');
        $feed = new MemoryFeed();
        $bus = new RecordingBus();
        $cursors = new MongoSubscriptions($this->database);
        $quiet = static function (): void {
        };
        $rule = new FailureRule(new Registry($cursors, $quiet), $quiet);
        $runner = new ProcessRunner($store, $feed, $bus, [new $class()], $cursors, $quiet, $rule, static fn (): float => 0.0);
        $runner->start();

        return [$runner, $feed, $bus, $rule];
    }

    /** @return array<string, mixed> */
    private function doc(string $key): array
    {
        return (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => $key]);
    }
}

/** A store that runs one other writer right after its next load of instance `on`, as a concurrent lane would. */
final class InterleavingProcessStore extends MongoProcessStore
{
    public ?\Closure $meanwhile = null;
    public string $on = '';

    public function load(string $manager, string $key): ?array
    {
        $instance = parent::load($manager, $key);
        if ($this->meanwhile !== null && $key === $this->on) {
            $other = $this->meanwhile;
            $this->meanwhile = null;
            $other($this);
        }

        return $instance;
    }
}

/** A store whose event commits always lose the race, as under a storm of concurrent writers. */
final class MissingProcessStore extends MongoProcessStore
{
    public int $misses = 0;

    public function stepped(string $manager, array $instance, array $commands, int $eventPosition): bool
    {
        $this->misses++;

        return false;
    }
}
