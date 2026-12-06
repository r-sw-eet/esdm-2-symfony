<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\EventStream;
use App\Shared\EventStore\StoreConnection;
use App\Shared\Subscription\Failure;
use PHPUnit\Framework\TestCase;

/**
 * The PostgreSQL store on a real server: every index it needs sits on its own table, and its connections stay few.
 * Runs where `ESDM_TEST_PG_URL` names an empty database and pdo_pgsql is loaded; skipped elsewhere.
 */
final class PostgresIndexTest extends TestCase
{
    private \PDO $pdo;
    private string $url;

    protected function setUp(): void
    {
        $url = getenv('ESDM_TEST_PG_URL');
        if (!is_string($url) || $url === '' || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('needs ESDM_TEST_PG_URL and pdo_pgsql');
        }
        $root = dirname(__DIR__, 2) . '/runtime/Stores/Postgres/';
        // the store's other classes and its client library come from the app image
        $image = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($image) && $image !== '') {
            require_once $image;
        }
        require_once $root . 'StoreConnection.php';
        require_once $root . 'EventStore.php';
        require_once $root . 'EventStream.php';
        $this->url = $url;
        $parts = parse_url($url);
        $this->pdo = new \PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], (int) ($parts['port'] ?? 5432), ltrim((string) $parts['path'], '/')), (string) ($parts['user'] ?? 'postgres'), rawurldecode((string) ($parts['pass'] ?? '')), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('DROP TABLE IF EXISTS eventstore, eventstore_leftover CASCADE');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec('DROP TABLE IF EXISTS eventstore, eventstore_leftover CASCADE');
        }
    }

    /** Catches a probe that only connects: a role that may not read the event table must fail the boot, as nimbus's probe does. */
    public function testTheProbeNeedsTheEventTable(): void
    {
        $this->pdo->exec('DROP ROLE IF EXISTS w3_probe');
        $this->pdo->exec("CREATE ROLE w3_probe LOGIN PASSWORD 'probe'");
        $parts = parse_url($this->url);
        $url = sprintf('postgres://w3_probe:probe@%s:%d%s', $parts['host'], (int) ($parts['port'] ?? 5432), (string) $parts['path']);
        try {
            (new EventStore(new StoreConnection($this->url), 'test'))->setup();
            $this->pdo->exec('REVOKE ALL ON eventstore FROM PUBLIC');
            $error = null;
            try {
                (new EventStore(new StoreConnection($url), 'test'))->probe();
            } catch (\Throwable $e) {
                $error = $e;
            }
            self::assertNotNull($error, 'a role without SELECT on eventstore passed the probe');
            self::assertStringContainsString('42501', $error->getMessage());
        } finally {
            $this->pdo->exec('DROP TABLE IF EXISTS eventstore CASCADE');
            $this->pdo->exec('DROP ROLE IF EXISTS w3_probe');
        }
    }

    /** Catches IF NOT EXISTS skipping a name a leftover table holds, which boots a store whose table has no index. */
    public function testALeftoverIndexOfTheSameNameOnAnotherTableEndsTheBoot(): void
    {
        $this->pdo->exec('CREATE TABLE eventstore_leftover (subject TEXT, id BIGINT)');
        $this->pdo->exec('CREATE INDEX eventstore_subject_idx ON eventstore_leftover (subject, id)');

        $error = null;
        try {
            (new EventStore(new StoreConnection($this->url), 'test'))->setup();
        } catch (\PDOException $e) {
            $error = $e;
        }
        self::assertNotNull($error, 'the store booted without its subject index');
        self::assertStringContainsString('eventstore_subject_idx', $error->getMessage());
        self::assertSame(Failure::MISCONFIGURED, EventStore::classify($error, false), 'the role exits 78');
    }

    /** Catches an index of the right name and table over other columns, the same silent slowness. */
    public function testALeftoverIndexOfTheSameNameWithAnotherDefinitionEndsTheBoot(): void
    {
        // a first boot makes the table, then the index is swapped for one over other columns
        (new EventStore(new StoreConnection($this->url), 'test'))->setup();
        $this->pdo->exec('DROP INDEX eventstore_subject_idx');
        $this->pdo->exec('CREATE INDEX eventstore_subject_idx ON eventstore (type)');

        $error = null;
        try {
            (new EventStore(new StoreConnection($this->url), 'test'))->setup();
        } catch (\PDOException $e) {
            $error = $e;
        }
        self::assertNotNull($error, 'the store booted with a subject index over other columns');
        self::assertStringContainsString('eventstore_subject_idx', $error->getMessage());
        self::assertSame(Failure::MISCONFIGURED, EventStore::classify($error, false), 'the role exits 78');
    }

    /** Catches the check refusing the schema it made itself on a second boot. */
    public function testASecondBootKeepsItsOwnIndexes(): void
    {
        $store = new EventStore(new StoreConnection($this->url), 'test');
        $store->setup(['FineCharged']);
        $store->setup(['FineCharged']);
        $store->setup(['FineCharged', 'FinePaid']);
        $store->setup(['FineCharged', 'FinePaid']);

        $tables = $this->pdo->query("SELECT DISTINCT tablename FROM pg_indexes WHERE schemaname = current_schema() AND indexname LIKE 'eventstore\\_%'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['eventstore'], $tables);
    }

    /** Catches a connection held per subscription: with more subscriptions than connections, every read would wait. */
    public function testMoreSubscriptionsThanConnectionsStillHandleEvents(): void
    {
        $store = new EventStore(new StoreConnection($this->url), 'test');
        $store->setup();
        $before = $this->connections();
        $streams = [];
        for ($i = 0; $i < 24; $i++) {
            $stream = new EventStream($store);
            $stream->observe('/', -1);
            self::assertSame([], $stream->take(10, 10), 'nothing yet');
            $streams[] = $stream;
        }
        $this->pdo->exec("INSERT INTO eventstore (source, subject, type, payload) VALUES ('test', '/fine/f1', 'library.fine.fine-charged', '{}')");

        foreach ($streams as $i => $stream) {
            self::assertCount(1, $stream->take(10, 1000), 'subscription ' . $i . ' handles the event');
        }
        self::assertLessThanOrEqual(EventStore::FEED_CONNECTIONS, $this->connections() - $before, 'the feed pool of 3 serves every subscription, whatever their number');
        self::assertSame(3, EventStore::FEED_CONNECTIONS, 'the family feed pool');
    }

    private function connections(): int
    {
        return (int) $this->pdo->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND backend_type = 'client backend'")->fetchColumn();
    }
}
