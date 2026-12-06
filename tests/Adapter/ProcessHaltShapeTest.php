<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Process\MongoProcessStore;
use App\Shared\Process\ProcessRunner;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * Process instance halt documents an older generator wrote, on a real MongoDB (1001 M11): `halted: true`
 * or its bare error text reads as halted on the head outbox entry, 3 attempts, and the repair can name it.
 * Runs where `ESDM_TEST_MONGO_URL` names a server and the driver is loaded; skipped elsewhere.
 */
final class ProcessHaltShapeTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $url = getenv('ESDM_TEST_MONGO_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($url) || $url === '' || !class_exists(Client::class)) {
            self::markTestSkipped('needs ESDM_TEST_MONGO_URL and the MongoDB driver');
        }
        $this->database = (new Client($url))->selectDatabase('esdm_halt_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    /** Catches an older halt document read without its command, so /health names none and skip-instance cannot. */
    public function testAnOlderHaltDocumentReadsAsHaltedOnItsHeadEntryAndSkips(): void
    {
        $older = [
            'loan-1' => true,
            'loan-2' => 'charge-fine refused: the reader is blocked',
        ];
        foreach ($older as $key => $halted) {
            $this->database->selectCollection('process_instance')->insertOne(['manager' => 'loanWatch', 'doc' => json_encode([
                'key' => $key, 'state' => [], 'timers' => [], 'position' => 4, 'retired' => false, 'retiredAt' => null,
                'halted' => $halted, 'outbox' => [['id' => 'c-' . $key, 'command' => 'charge-fine', 'data' => []], ['id' => 'd-' . $key, 'command' => 'notify', 'data' => []]],
            ])]);
        }
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');

        $entries = array_map(static fn (array $instance): array => ProcessRunner::haltedEntry('loanWatch', $instance), $store->haltedInstances('loanWatch'));
        self::assertCount(2, $entries);
        foreach ($entries as $entry) {
            $key = $entry['instance'];
            self::assertSame(['id' => 'c-' . $key, 'type' => 'charge-fine'], $entry['command'], $key);
            self::assertSame($older[$key] === true ? 'unknown' : $older[$key], $entry['error'], $key);
            self::assertSame(3, $entry['attempts'], $key);
            self::assertIsString($entry['since'], $key);
            self::assertSame('pm_loan_watch_1', $entry['id']);
        }

        self::assertTrue($store->skipInstance('loanWatch', 'loan-1'));
        $after = $store->load('loanWatch', 'loan-1');
        self::assertFalse($after['halted']);
        self::assertSame(['d-loan-1'], array_column($after['outbox'], 'id'), 'the halted head is dropped, the rest waits to be sent');
        self::assertSame(['loan-2'], array_column($store->haltedInstances('loanWatch'), 'key'));
        self::assertSame(['loan-1'], array_column($store->pending('loanWatch', 10, ''), 'key'), 'the worker picks it up again');
    }

    /** Catches an older instance record without a field the reader needs: the move into the manager's collection or a repair failed on it. */
    public function testAnOlderRecordWithoutSomeFieldsReadsWithTheFieldsOfANewInstance(): void
    {
        $old = $this->database->selectCollection('process_instance');
        $old->insertOne(['manager' => 'loanWatch', 'doc' => json_encode(['key' => 'loan-3', 'halted' => 'charge-fine refused', 'outbox' => [['id' => 'c-3', 'command' => 'charge-fine', 'data' => []]]])]);
        $old->insertOne(['manager' => 'loanWatch', 'doc' => json_encode(['key' => 'loan-4', 'state' => ['paid' => true]])]);
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');

        self::assertSame(['loan-3'], array_column($store->haltedInstances('loanWatch'), 'key'));
        $plain = $store->load('loanWatch', 'loan-4');
        self::assertSame(['paid' => true], $plain['state']);
        self::assertSame([[], [], [], -1, false, null, false], [$plain['timers'], $plain['outbox'], $plain['inbox'], $plain['position'], $plain['retired'], $plain['retiredAt'], $plain['halted']]);
        self::assertSame([], $store->pending('loanWatch', 10, ''), 'nothing owed');

        self::assertTrue($store->skipInstance('loanWatch', 'loan-3'));
        $after = $store->load('loanWatch', 'loan-3');
        self::assertSame([false, [], false], [$after['halted'], $after['outbox'], $after['retired']]);
        self::assertSame([], $store->haltedInstances('loanWatch'));
    }

    /** Catches a store that keeps its own record shape: a nimbus-shaped halted instance must list, cap at 100 on /health, and all for `ops status`. */
    public function testNimbusShapedHaltRecordsListCappedAndInFull(): void
    {
        $docs = [];
        for ($i = 101; $i >= 1; $i--) {
            $docs[] = ['_id' => sprintf('hl.%03d', $i), 'state' => (object) [], 'position' => 0, 'retired' => false, 'retiredAt' => null, 'timers' => (object) [], 'nextDue' => null, 'outbox' => [],
                'halted' => ['error' => 'planted', 'command' => null, 'event' => ['id' => '7', 'type' => 'loan-overdue'], 'attempts' => 3, 'since' => '2026-12-01T00:00:00.000Z'], 'parked' => false];
        }
        $this->database->selectCollection('pm_loan_watch')->insertMany($docs);
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');

        $listed = $store->haltedInstances('loanWatch');
        self::assertCount(MongoProcessStore::HALTED_LIST_CAP, $listed);
        self::assertSame(['hl.001', 'hl.100'], [$listed[0]['key'], $listed[99]['key']], 'the first 100 by instance id');
        self::assertCount(101, $store->haltedInstances('loanWatch', null));
        $entry = ProcessRunner::haltedEntry('loanWatch', $listed[0]);
        self::assertSame(['id' => 'pm_loan_watch_1', 'instance' => 'hl.001', 'command' => null, 'error' => 'planted', 'attempts' => 3, 'since' => '2026-12-01T00:00:00.000Z', 'event' => ['id' => '7', 'type' => 'loan-overdue']], $entry);
    }

    /** Catches a record written in a shape of its own: the runner's instance lands as the family InstanceDoc, its inbox apart. */
    public function testTheRecordIsTheFamilyInstanceDoc(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');
        $store->save('loanWatch', ['key' => 'loan-9', 'state' => ['due' => 1], 'timers' => ['overdue' => ['armingId' => 'a-1', 'due' => '2026-12-02T00:00:00.000Z']], 'position' => 5, 'retired' => false, 'retiredAt' => null,
            'outbox' => [['id' => 'c-9', 'command' => 'charge-fine', 'type' => 'library.fine.charge-fine', 'payload' => ['amount' => 3]]], 'halted' => true,
            'haltedBy' => ['step' => 'command:c-9', 'command' => 'c-9', 'error' => 'refused', 'attempts' => 3, 'since' => '2026-12-01T00:00:00.000Z'],
            'failures' => ['step' => 'command:c-9', 'count' => 3],
            'inbox' => [['position' => 6, 'type' => 'loan-returned', 'name' => 'LoanReturned', 'data' => [], 'time' => '2026-12-01T00:00:00.000Z']]]);

        $doc = (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => 'loan-9']);
        unset($doc['_id']);
        self::assertSame(['state', 'position', 'retired', 'retiredAt', 'timers', 'nextDue', 'outbox', 'halted', 'failures', 'parked'], array_keys($doc));
        self::assertSame(['error' => 'refused', 'command' => ['id' => 'c-9', 'type' => 'charge-fine'], 'event' => null, 'attempts' => 3, 'since' => '2026-12-01T00:00:00.000Z'], $doc['halted']);
        self::assertSame([['id' => 'c-9', 'command' => 'charge-fine', 'type' => 'library.fine.charge-fine', 'data' => ['amount' => 3]]], $doc['outbox']);
        self::assertSame('2026-12-02T00:00:00.000Z', $doc['nextDue'], 'the earliest due of its timers, halted or not');
        self::assertTrue($doc['parked']);
        self::assertSame(1, $this->database->selectCollection('pm_loan_watch_inbox')->countDocuments(['instance' => 'loan-9']));

        $back = $store->load('loanWatch', 'loan-9');
        self::assertSame(['command:c-9', 3], [$back['failures']['step'], $back['failures']['count']]);
        self::assertSame([6], array_column($back['inbox'], 'position'));
        self::assertTrue($store->retryInstance('loanWatch', 'loan-9'));
        self::assertSame(['loan-9'], array_column($store->replaying('loanWatch', 10), 'key'), 'the repaired inbox waits to be applied');
        $after = $store->load('loanWatch', 'loan-9');
        $after['inbox'] = [];
        $store->save('loanWatch', $after);
        self::assertSame(0, $this->database->selectCollection('pm_loan_watch_inbox')->countDocuments(['instance' => 'loan-9']), 'a drained inbox leaves its collection');
    }

    /** Catches optional fields written for an instance that has none: `parked`, the counts and position -1 (blueprint section 7). */
    public function testAnInstanceNeverParkedNorFailedStoresOnlyTheFieldsItHas(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');
        $store->save('loanWatch', ['key' => 'loan-7', 'state' => [], 'timers' => [], 'position' => -1, 'retired' => false, 'retiredAt' => null, 'outbox' => [], 'halted' => false, 'inbox' => []]);

        $doc = (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => 'loan-7']);
        self::assertSame(['_id', 'state', 'position', 'retired', 'retiredAt', 'timers', 'nextDue', 'outbox', 'halted'], array_keys($doc));
        self::assertSame(-1, $doc['position'], 'no event applied yet');
        self::assertSame([], $store->haltedInstances('loanWatch', null));
        self::assertSame([], $store->replaying('loanWatch', 10));
        self::assertSame([-1, false], [$store->load('loanWatch', 'loan-7')['position'], $store->load('loanWatch', 'loan-7')['halted']]);
    }

    /** Catches a skipped timer halt that reads the arming id as an event position, and a halted record that drops its `nextDue`. */
    public function testATimerHaltKeepsItsDueAndSkipsWithoutMovingThePosition(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');
        $store->save('loanWatch', ['key' => 'loan-5', 'state' => [], 'position' => 4, 'retired' => false, 'retiredAt' => null, 'outbox' => [], 'inbox' => [],
            'timers' => ['remind' => ['armingId' => '9876abcd-0000-5000-8000-000000000000', 'due' => '2026-12-01T00:00:05.000Z']],
            'halted' => true, 'haltedBy' => ['step' => 'timer:remind:9876abcd-0000-5000-8000-000000000000', 'error' => 'boom', 'attempts' => 3, 'since' => '2026-12-01T00:00:06.000Z'],
            'stepFailures' => ['step' => 'timer:remind:9876abcd-0000-5000-8000-000000000000', 'count' => 3]]);

        $doc = (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => 'loan-5']);
        self::assertSame('2026-12-01T00:00:05.000Z', $doc['nextDue'], 'the earliest due of its timers, halted or not');
        self::assertSame([], $store->due('loanWatch', '2026-12-02T00:00:00.000Z', 10), 'a halted instance fires nothing');
        self::assertNull($store->nextDue('loanWatch'));

        self::assertTrue($store->skipInstance('loanWatch', 'loan-5'));
        $after = $store->load('loanWatch', 'loan-5');
        self::assertSame([4, false], [$after['position'], $after['halted']]);
        self::assertArrayNotHasKey('stepFailures', (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => 'loan-5']));
    }

    /** Catches one count for the outbox command and the failing step: a step failure wiped the command's count. */
    public function testTheCommandCountAndTheStepCountAreStoredApart(): void
    {
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');
        $store->save('loanWatch', ['key' => 'loan-8', 'state' => [], 'timers' => [], 'position' => 4, 'retired' => false, 'retiredAt' => null, 'halted' => false, 'inbox' => [],
            'outbox' => [['id' => 'c-8', 'command' => 'charge-fine', 'type' => 'library.fine.charge-fine', 'payload' => []]],
            'failures' => ['step' => 'command:c-8', 'count' => 2],
            'stepFailures' => ['step' => 'timer:remind:a-8', 'count' => 1]]);

        $doc = (array) $this->database->selectCollection('pm_loan_watch')->findOne(['_id' => 'loan-8']);
        self::assertSame([2, 1, 'timer:remind:a-8'], [$doc['failures'] ?? null, $doc['stepFailures'] ?? null, $doc['failingStep'] ?? null]);

        $this->database->selectCollection('pm_loan_watch')->insertOne(['_id' => 'loan-9', 'state' => (object) [], 'position' => 6, 'retired' => false, 'retiredAt' => null, 'timers' => (object) [], 'nextDue' => null,
            'outbox' => [['id' => 'c-9', 'command' => 'charge-fine', 'type' => 'library.fine.charge-fine', 'data' => (object) []]], 'halted' => null,
            'failures' => 1, 'stepFailures' => 2, 'failingStep' => 'event:5']);
        $back = $store->load('loanWatch', 'loan-9');
        self::assertSame([['step' => 'command:c-9', 'count' => 1], ['step' => 'event:5', 'count' => 2]], [$back['failures'] ?? null, $back['stepFailures'] ?? null]);
    }

    /** Catches an older record `{_id, state, timers}` without `nextDue`: the tick selects by it, so its timer never fired. */
    public function testAnOlderRecordWithTimersButNoNextDueBecomesDue(): void
    {
        $this->database->selectCollection('pm_loan_watch')->insertOne(['_id' => 'loan-5', 'state' => ['due' => 1], 'timers' => ['overdue' => ['armingId' => 'a-5', 'due' => '2026-01-01T00:00:00.000Z']]]);
        $this->database->selectCollection('pm_loan_watch')->insertOne(['_id' => 'loan-6', 'state' => []]);
        $store = new MongoProcessStore($this->database);
        $store->setup('loanWatch');

        self::assertSame(['loan-5'], array_column($store->due('loanWatch', '2026-12-01T00:00:00.000Z', 10), 'key'));
        $plain = $store->load('loanWatch', 'loan-6');
        self::assertSame([[], [], -1, false], [$plain['timers'], $plain['outbox'], $plain['position'], $plain['halted']]);
    }
}
