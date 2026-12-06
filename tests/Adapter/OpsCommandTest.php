<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\StoreConnection;
use App\Shared\Ops\Heartbeat;
use App\Shared\Ops\OpsCommand;
use App\Shared\Ops\StatusBoard;
use App\Shared\Subscription\MongoSubscriptions;
use App\Shared\Subscription\Registry;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The repair CLI on real stores (D5, 1002 section 13): one JSON document per command, exit 0 ok, 1 halted or
 * refused, 2 unknown id, 3 store, 64 usage; `--alive` reads the worker's beat and never fails on a halt.
 * Runs in the app image (`ESDM_TEST_MONGO_URL`, `ESDM_TEST_PG_URL`); skipped elsewhere.
 */
final class OpsCommandTest extends TestCase
{
    private Database $database;
    private string $beat;
    private string $stderr = '';
    private static ?bool $runtimeLoader = null;

    protected function setUp(): void
    {
        $mongo = getenv('ESDM_TEST_MONGO_URL');
        $pg = getenv('ESDM_TEST_PG_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        // not keyed on the driver class: the repo's dev dependencies ship it too, and the store needs the image's async library
        if (is_string($autoload) && $autoload !== '' && !function_exists('Amp\\async')) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($mongo) || $mongo === '' || !is_string($pg) || $pg === '' || !class_exists(Client::class) || !class_exists(CommandTester::class)) {
            self::markTestSkipped('needs the app image with ESDM_TEST_MONGO_URL and ESDM_TEST_PG_URL');
        }
        // the Postgres store under test loads from the runtime, not from the image's generated copy
        self::$runtimeLoader ??= spl_autoload_register(static function (string $class): void {
            $file = dirname(__DIR__, 2) . '/runtime/Stores/Postgres/' . substr($class, strlen('App\\Shared\\EventStore\\')) . '.php';
            if (str_starts_with($class, 'App\\Shared\\EventStore\\') && is_file($file)) {
                require_once $file;
            }
        }, true, true);
        $this->database = (new Client($mongo))->selectDatabase('esdm_ops_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
        (new EventStore(new StoreConnection($pg), 'https://test'))->setup([]);
        $this->beat = sys_get_temp_dir() . '/esdm-ops-test-' . getmypid() . '.alive';
        putenv('OPS_HEARTBEAT=' . $this->beat);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
            @unlink($this->beat);
            putenv('OPS_HEARTBEAT');
        }
    }

    /** Catches an ops CLI whose answers or exit codes differ from the family's. */
    public function testEveryCommandAnswersOneJsonDocumentWithTheFamilyExitCode(): void
    {
        $ops = $this->ops();
        self::assertSame(OpsCommand::USAGE, $this->call($ops, ['action' => 'retry'])[0], 'a missing argument');
        self::assertSame(OpsCommand::USAGE, $this->call($ops, ['action' => 'nonsense'])[0]);
        self::assertSame(OpsCommand::USAGE, $this->call($ops, ['action' => 'status', '--nonsense' => true])[0], 'an unknown option is a usage error, as in nimbus');
        self::assertSame(OpsCommand::USAGE, $this->call($ops, ['action' => 'retry', 'arguments' => ['policy_x_1'], '--alive' => true])[0]);

        [$code, $status] = $this->call($ops, ['action' => 'status']);
        self::assertSame(0, $code, 'nothing halted');
        self::assertSame('OK', $status['status']['subscriptions']);
        self::assertSame(['policy_block_on_fee_1'], array_column($status['subscriptions'], 'id'));

        $registry = new Registry(new MongoSubscriptions($this->database));
        $registry->register('policy_block_on_fee_1');
        $registry->halt('policy_block_on_fee_1', ['id' => '7', 'type' => 'library.fine.fine-charged'], 'refused', 3);
        [$code, $status] = $this->call($ops, ['action' => 'status']);
        self::assertSame(OpsCommand::HALTED, $code);
        self::assertSame('HALTED', $status['status']['subscriptions']);
        self::assertSame(['id' => '7', 'type' => 'library.fine.fine-charged'], $status['haltedSubscriptions'][0]['event']);

        self::assertSame(OpsCommand::UNKNOWN, $this->call($ops, ['action' => 'retry', 'arguments' => ['policy_nothing_1']])[0]);
        self::assertSame(OpsCommand::HALTED, $this->call($ops, ['action' => 'skip', 'arguments' => ['policy_block_on_fee_1', '8']])[0], 'the wrong event');
        self::assertSame(0, $this->call($ops, ['action' => 'skip', 'arguments' => ['policy_block_on_fee_1', '7']])[0]);
        self::assertStringContainsString('CRITICAL Subscription policy_block_on_fee_1 skips event 7 by ops skip', $this->stderr, 'a skip is logged at critical level');
        self::assertSame(OpsCommand::HALTED, $this->call($ops, ['action' => 'retry', 'arguments' => ['policy_block_on_fee_1']])[0], 'not halted any more');
        self::assertSame(OpsCommand::UNKNOWN, $this->call($ops, ['action' => 'retry-instance', 'arguments' => ['pm_nothing_1', 'a']])[0]);
        self::assertSame(OpsCommand::UNKNOWN, $this->call($ops, ['action' => 'skip-instance', 'arguments' => ['pm_loan_watch_1', 'none', 'c-1']])[0]);
    }

    /** Catches a skip past a failed read: there is no event to pass over, so the cursor would jump to a number the operator typed. */
    public function testASkipOfAFailedReadIsTheWrongEvent(): void
    {
        $ops = $this->ops();
        $registry = new Registry(new MongoSubscriptions($this->database));
        $registry->register('policy_block_on_fee_1');
        $registry->halt('policy_block_on_fee_1', ['id' => '4', 'type' => 'read-after'], 'SQLSTATE[42P01] relation "eventstore" does not exist', 3);

        [$code, $answer] = $this->call($ops, ['action' => 'skip', 'arguments' => ['policy_block_on_fee_1', '4']]);
        self::assertSame([OpsCommand::HALTED, 'WRONG_EVENT'], [$code, $answer['error'] ?? null]);
        self::assertSame('halted', (new MongoSubscriptions($this->database))->load('policy_block_on_fee_1')['state']);
    }

    /** Catches a subscription retrying on an unreachable store for over 5 minutes that ops and /health still call fine. */
    public function testARetryOnAnUnreachableStoreForFiveMinutesIsDegraded(): void
    {
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 301);
        (new MongoSubscriptions($this->database))->save(['id' => 'policy_block_on_fee_1', 'state' => 'retrying', 'event' => ['id' => '4', 'type' => 'read-after'], 'error' => 'connection refused', 'attempts' => 0, 'since' => $since, 'transientSince' => $since]);
        [$code, $status] = $this->call($this->ops(), ['action' => 'status']);
        self::assertSame(OpsCommand::HALTED, $code, 'ops status exits 1 when degraded');
        self::assertSame('DEGRADED', $status['status']['subscriptions']);
        self::assertSame([['id' => 'policy_block_on_fee_1', 'since' => $since, 'error' => 'connection refused']], $status['degraded']);

        $recent = gmdate('Y-m-d\TH:i:s\Z', time() - 200);
        (new MongoSubscriptions($this->database))->save(['id' => 'policy_block_on_fee_1', 'state' => 'retrying', 'event' => ['id' => '4', 'type' => 'read-after'], 'error' => 'connection refused', 'attempts' => 0, 'since' => $recent, 'transientSince' => $recent]);
        [$code, $status] = $this->call($this->ops(), ['action' => 'status']);
        self::assertSame(0, $code, 'under 5 minutes: retrying, not degraded');
        self::assertSame('OK', $status['status']['subscriptions']);
    }

    /** Catches a liveness check that a halt fails (the container would restart) or that a dead worker passes. */
    public function testAliveReadsTheBeatAndNeverTheHalts(): void
    {
        $ops = $this->ops();
        $registry = new Registry(new MongoSubscriptions($this->database));
        $registry->register('policy_block_on_fee_1');
        $registry->halt('policy_block_on_fee_1', ['id' => '7', 'type' => 'library.fine.fine-charged'], 'refused', 3);

        [$code, $answer] = $this->call($ops, ['action' => 'status', '--alive' => true]);
        self::assertSame(1, $code, 'no beat yet');
        self::assertFalse($answer['alive']);

        Heartbeat::beat();
        [$code, $answer] = $this->call($ops, ['action' => 'status', '--alive' => true]);
        self::assertSame(0, $code, 'beating, halted or not');
        self::assertTrue($answer['alive']);

        touch($this->beat, time() - Heartbeat::STALE_SECONDS - 1);
        self::assertSame(1, $this->call($ops, ['action' => 'status', '--alive' => true])[0], 'a stale beat');
    }

    /** Catches an ops CLI that crashes or answers 0 when the read store is closed: exit 3 STORE_UNAVAILABLE. */
    public function testStatusAgainstAClosedReadStoreExitsThreeStoreUnavailable(): void
    {
        $closed = (new Client('mongodb://127.0.0.1:1/?serverSelectionTimeoutMS=300&connectTimeoutMS=300'))->selectDatabase('app', ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
        $pg = (string) getenv('ESDM_TEST_PG_URL');
        $ops = new OpsCommand(new StatusBoard($closed, ['policy_block_on_fee_1'], ['loanWatch']), new EventStore(new StoreConnection($pg), 'https://test'), $closed);

        [$code, $answer] = $this->call($ops, ['action' => 'status']);
        self::assertSame(OpsCommand::STORE, $code);
        self::assertSame('STORE_UNAVAILABLE', $answer['error'] ?? null);
    }

    private function ops(): OpsCommand
    {
        $pg = (string) getenv('ESDM_TEST_PG_URL');

        return new OpsCommand(new StatusBoard($this->database, ['policy_block_on_fee_1'], ['loanWatch']), new EventStore(new StoreConnection($pg), 'https://test'), $this->database);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    private function call(OpsCommand $ops, array $input): array
    {
        $tester = new CommandTester($ops);
        $code = $tester->execute($input, ['capture_stderr_separately' => true]);
        $this->stderr = $tester->getErrorOutput();
        $lines = array_values(array_filter(explode("\n", trim($tester->getDisplay()))));
        $json = $code === OpsCommand::USAGE ? null : json_decode((string) ($lines[0] ?? ''), true);
        if ($code !== OpsCommand::USAGE) {
            self::assertCount(1, $lines, 'one JSON document');
            self::assertIsArray($json);
        }

        return [$code, $json];
    }
}
