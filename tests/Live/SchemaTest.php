<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

/** How the PostgreSQL event store gets its schema, beside running apps and older releases. */
final class SchemaTest extends LiveTestCase
{
    private const HELPERS = <<<'PHP'
    use App\Shared\EventStore\HashChain;
    $add = static fn (int $n) => append('/loan/l' . $n, 'library.loan.hold-placed', ['id' => 'l' . $n, 'heldFor' => 'r']);
    /** A read of somebody else that keeps its lock on the event table until it is let go. */
    $reader = static function (): Closure {
        $other = Kit\pdo(getenv('DATABASE_URL'));
        $other->beginTransaction();
        $other->query('SELECT count(*) FROM eventstore')->fetchAll();

        return static fn () => $other->rollBack();
    };
    $timed = static function (Closure $call): float {
        $from = microtime(true);
        $call();

        return microtime(true) - $from;
    };
    $intact = static fn (int $checked): array => ['intact' => true, 'brokenAt' => null, 'checked' => $checked, 'unchecked' => 0];

    PHP;

    /** What the start of a release before the versioned names does: its own function and trigger, with another hash. */
    private const OLDER_BOOT = <<<'SQL'
        CREATE OR REPLACE FUNCTION eventstore_hash_chain() RETURNS trigger AS $$
        BEGIN
            NEW.predecessor_hash := 'older';
            NEW.hash := md5(NEW.id::text);
            RETURN NEW;
        END $$ LANGUAGE plpgsql;
        CREATE OR REPLACE TRIGGER eventstore_hash_chain BEFORE INSERT ON eventstore FOR EACH ROW EXECUTE FUNCTION eventstore_hash_chain();
        INSERT INTO eventstore (source, subject, type, payload, correlation_id, causation_id) VALUES ('s', '/loan/older', 'library.loan.hold-placed', '{}', '', '');
        SQL;

    // blueprint-test: R8-3.older-release-keeps-the-chain
    public function testAnOlderReleaseThatStartsAgainAndWritesLeavesTheChainIntact(): void
    {
        self::assertSame([[0, true], ['eventstore_hash_chain_v1', 'eventstore_notify'], [0, true]], self::schema(<<<'PHP'
        boot();
        $add(1);
        change($input);
        $add(2);
        $beside = ops('verify');
        boot();
        $triggers = array_column(sql("SELECT tgname FROM pg_trigger WHERE tgrelid = 'eventstore'::regclass AND NOT tgisinternal ORDER BY tgname"), 'tgname');
        $add(3);
        $after = ops('verify');
        return [[$beside['code'], $beside['answer'] === $intact(3)], $triggers, [$after['code'], $after['answer'] === $intact(4)]];
        PHP, self::OLDER_BOOT));
    }

    // blueprint-test: R8-6.complete-schema-is-left-alone
    public function testAStartOnACompleteSchemaWaitsForNoReaderAndHoldsUpNoAppend(): void
    {
        [$start, $append] = self::schema(<<<'PHP'
        boot();
        $add(1);
        store()->close();
        $release = $reader();
        $got = together([
            static fn (): float => $timed(static fn () => store()->setup()),
            static function () use ($timed, $add): float {
                usleep(300_000);

                return $timed(static fn () => $add(2));
            },
        ]);
        $release();
        return $got;
        PHP);
        self::assertLessThan(15, max($start, $append));
    }

    // blueprint-test: R8-6.schema-change-gives-way
    public function testASchemaChangeThatWaitsForAReaderGivesWayToTheAppends(): void
    {
        [$first, $append, $needed] = self::schema(<<<'PHP'
        boot();
        $add(1);
        store()->close();
        change('ALTER TABLE eventstore ALTER COLUMN correlation_id SET NOT NULL');
        $release = $reader();
        $got = together([
            static fn (): string => judge(static fn () => store()->setup())[0],
            static function () use ($timed, $add): float {
                usleep(300_000);

                return $timed(static fn () => $add(2));
            },
        ]);
        $release();
        store()->setup();
        return [...$got, sql("SELECT attnotnull AS needed FROM pg_attribute WHERE attrelid = 'eventstore'::regclass AND attname = 'correlation_id'")[0]['needed']];
        PHP);
        self::assertSame(['transient', false], [$first, $needed]);
        self::assertLessThan(15, $append);
    }

    // blueprint-test: R8-6.probe-changes-nothing
    public function testAProbeRunsNoSchemaStatement(): void
    {
        self::assertSame(['misconfigured', 0, ['passes', true]], self::schema(<<<'PHP'
        $empty = judge(static fn () => store()->probe())[0];
        $tables = sql("SELECT count(*) AS n FROM pg_class WHERE relname LIKE 'eventstore%'")[0]['n'];
        boot();
        $release = $reader();
        [$full, $ms] = judge(static fn () => store()->probe());
        $release();
        return [$empty, $tables, [$full, $ms < 15_000]];
        PHP));
    }

    // blueprint-test: R8-6.conflict-is-found-before-any-change
    public function testAnIndexConflictIsFoundBeforeAnythingIsChanged(): void
    {
        self::assertSame(['misconfigured', true], self::schema(<<<'PHP'
        boot();
        $add(1);
        change('ALTER TABLE eventstore DROP COLUMN hash_version; DROP TRIGGER eventstore_hash_chain_v1 ON eventstore; DROP INDEX eventstore_subject_idx;
            CREATE TABLE other (subject text, id bigint); CREATE INDEX eventstore_subject_idx ON other (subject, id)');
        $shape = static fn (): array => sql("SELECT attname FROM pg_attribute WHERE attrelid = 'eventstore'::regclass AND attnum > 0 AND NOT attisdropped UNION ALL SELECT tgname FROM pg_trigger WHERE tgrelid = 'eventstore'::regclass AND NOT tgisinternal");
        $before = $shape();
        return [judge(static fn () => store()->setup())[0], $shape() === $before];
        PHP));
    }

    // blueprint-test: R8-6.verify-reads-in-pages
    public function testOpsVerifyReadsInPagesUpToTheHeadAtItsStart(): void
    {
        self::assertSame([true, true, true], self::schema(<<<'PHP'
        boot();
        $count = 2 * HashChain::VERIFY_PAGE + 10;
        $fill = static fn (int $from, int $to) => change("INSERT INTO eventstore (source, subject, type, payload) SELECT 's', '/row/' || n, 'test.row.a', '{}' FROM generate_series($from, $to) n ORDER BY n");
        $fill(1, $count);
        // more rows arrive between the pages: they are not part of this check
        $sql = new class($fill, $count) implements App\Shared\EventStore\Sql {
            public int $pages = 0;
            private App\Shared\EventStore\PooledSql $sql;

            public function __construct(private readonly Closure $fill, private readonly int $count)
            {
                $this->sql = new App\Shared\EventStore\PooledSql(getenv('DATABASE_URL'), 1);
            }

            public function rows(string $sql, array $params = [], int $deadlineMs = 10_000): array
            {
                $rows = $this->sql->rows($sql, $params, $deadlineMs);
                if (str_contains($sql, 'LIMIT ' . HashChain::VERIFY_PAGE) && ++$this->pages === 1) {
                    ($this->fill)($this->count + 1, $this->count + 100);
                }

                return $rows;
            }
        };
        $whole = HashChain::verify($sql) === $intact($count);
        $pages = $sql->pages >= 3;
        $at = HashChain::VERIFY_PAGE + 1;
        change("ALTER TABLE eventstore DISABLE TRIGGER USER; UPDATE eventstore SET source = 'changed' WHERE id = $at");
        return [$whole, $pages, HashChain::verify($sql)['brokenAt'] === (string) $at];
        PHP));
    }

    // blueprint-test: R8-11.null-correlation-is-none
    public function testAnEventWithoutACorrelationHasNoneWhenItIsRead(): void
    {
        self::assertSame([[''], 1, false], self::schema(<<<'PHP'
        boot();
        env('DEV_CONSOLE', 'true');
        change("INSERT INTO eventstore (source, subject, type, payload) VALUES ('s', '/loan/l1', 'library.loan.hold-placed', '{\"id\": \"l1\", \"heldFor\": \"r\"}')");
        $read = array_map(static fn (StoredEvent $e): string => $e->correlationId, iterator_to_array(store()->load('/loan/l1'), false));
        $body = get('/_dev/events')['body'];
        return [$read, count($body), str_contains(json_encode($body), '"null"')];
        PHP));
    }

    /** The table of the generator this one replaced moves aside, and its events keep their ids without a seal. */
    public function testTheEventsOfTheFormerGeneratorAreCopiedIn(): void
    {
        self::assertSame([[[2, '/loan/l1', null], [4, '/loan/l1', null], [5, '/loan/l2', 1]], ['intact' => true, 'brokenAt' => null, 'checked' => 1, 'unchecked' => 2]], self::schema(<<<'PHP'
        change("CREATE TABLE eventstore (id BIGSERIAL PRIMARY KEY, aggregate TEXT, aggregate_id TEXT, playhead INT, event TEXT, payload JSON, recorded_on TIMESTAMPTZ);
            INSERT INTO eventstore VALUES (2, 'loan', 'l1', 1, 'library.loan.loan-opened', '{}', now()), (4, 'loan', 'l1', 2, 'library.loan.hold-placed', '{}', now())");
        boot();
        $add(2);
        boot();
        return [array_map('array_values', sql('SELECT id, subject, hash_version FROM eventstore ORDER BY id')), ops('verify')['answer']];
        PHP));
    }

    private static function schema(string $body, mixed $input = null): mixed
    {
        return self::inApp(App::POSTGRES, self::HELPERS . $body, $input);
    }
}
