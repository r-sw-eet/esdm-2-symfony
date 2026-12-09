<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/** The numbers a generated app runs with, and the bounds of its memos and reads. */
final class ConstantsTest extends LiveTestCase
{
    private const SEARCH = '0009-search-index';

    private const COMMON = [
        'Subscription\Failure' => ['DETERMINISTIC_ATTEMPTS' => 3, 'INITIAL_DELAY_MS' => 500, 'MAX_DELAY_MS' => 30_000, 'CAUSE_DEPTH' => 32, 'UNREADABLE_ERROR' => 'unreadable error'],
        'Subscription\Registry' => ['DEGRADED_AFTER_MS' => 300_000],
        'Subscription\Runner' => ['IN_FLIGHT' => 16, 'WINDOW' => 1024, 'WINDOW_BYTES' => 67_108_864, 'STOP_DEADLINE_MS' => 8_000, 'SAVE_EVERY_MS' => 100, 'RELEASE_POLL_MS' => 1000, 'STANDSTILL_MS' => 30_000],
        'Subscription\Feed' => ['PAGE' => 100, 'PAGE_BYTES' => 8_388_608],
        'Ops\Supervisor' => ['BEAT_SECONDS' => 5, 'STANDSTILL_SECONDS' => 30],
        'Ops\Heartbeat' => ['STALE_SECONDS' => 30],
        'Ops\WorkerBeat' => ['EVERY_MS' => 10_000, 'STALE_MS' => 60_000],
        'Ops\Health' => ['DEADLINE_MS' => 2000],
        'Ops\Boot' => ['MISCONFIGURED' => 78],
        'Ops\Telemetry' => ['EXPORT_INTERVAL_MS' => 10_000],
        'Query\Text' => ['FOLDED_LIMIT' => 50_000],
        'Query\QueryEngine' => ['FACTOR_LIMIT' => 200_000],
        'EventStore\Write' => ['ATTEMPTS' => 3, 'BOUNDARY_ATTEMPTS' => 16],
        'Process\Engine' => ['COMMIT_RACES' => 16, 'TICK_MS' => 250, 'MAX_DISPATCHES' => 8, 'MAX_WAKE_MS' => 3_600_000],
        'Process\Instances' => ['HALTED_LIST_CAP' => 100],
        'Rows\ReadTable' => ['UPGRADE_BATCH' => 500, 'DELETED_KEEP_MS' => 86_400_000, 'DELETED_SWEEP_MS' => 3_600_000],
        'Http\Payload' => ['MAX_BODY_DEPTH' => 100],
        'Http\Door' => ['MAX_ID_CHARS' => 200],
        'Http\Body' => ['MAX_BODY_BYTES' => 1_048_576],
        'External\ExternalCall' => ['HANDLER_ROUNDS' => 2, 'ROUND_PAUSE_MS' => 1000, 'OUTBOUND_TIMEOUT_MS' => 10_000],
    ];

    private const OF_STORE = [
        App::ESDB => ['EventStore\StoreConnection' => ['STALL_MS' => 10_000]],
        App::POSTGRES => [
            'EventStore\StoreConnection' => ['READ_DEADLINE_MS' => 10_000, 'WRITE_DEADLINE_MS' => 20_000, 'PG_CONNECT_TIMEOUT_MS' => 5_000, 'IDLE_TRANSACTION_MS' => 5_000],
            'EventStore\EventStore' => ['APPEND_LOCK' => 4711, 'FEED_CONNECTIONS' => 3],
            'EventStore\EventStream' => ['POLL_INTERVAL_MS' => 2_000],
            'EventStore\AppendQueue' => ['APPEND_BATCH' => 32],
            'EventStore\StoreServer' => ['CONNECTIONS' => 10],
            'EventStore\Schema' => ['LOCK' => 4712, 'LOCK_TIMEOUT_MS' => 2_000],
            'EventStore\HashChain' => ['VERIFY_PAGE' => 5_000],
        ],
    ];

    private const HEALTHCHECK = ['interval' => '30s', 'timeout' => '5s', 'retries' => 3, 'start_period' => '120s', 'start_interval' => '1s'];

    // blueprint-test: S4.constants-have-their-values
    #[DataProvider('targets')]
    public function testEveryConstantHasItsValue(string $target): void
    {
        $wanted = self::COMMON + self::OF_STORE[$target];
        self::assertSame($wanted, self::inApp($target, <<<'PHP'
        foreach ($input as $class => $names) {
            foreach ($names as $name) {
                $found[$class][$name] = (new ReflectionClassConstant('App\\Shared\\' . $class, $name))->getValue();
            }
        }
        return $found;
        PHP, array_map(array_keys(...), $wanted), 'external-systems'));
        $services = Yaml::parse(App::files('library', $target)['compose.yaml'])['services'];
        foreach (['api', 'worker'] as $role) {
            self::assertSame(['2', '1g', 'app'], [$services[$role]['cpus'], $services[$role]['mem_limit'], $services[$role]['environment']['MONGO_DB']], $role);
        }
        foreach (['api', 'worker', 'eventstore', 'readstore'] as $service) {
            self::assertSame(self::HEALTHCHECK, array_diff_key($services[$service]['healthcheck'], ['test' => 0]), $service);
        }
    }

    // blueprint-test: R5-2.mongo-bounds-are-set
    #[DataProvider('targets')]
    public function testTheClientOfTheReadStoreHasItsBounds(string $target): void
    {
        [$bounds, $silent, $unreachable] = self::inApp($target, <<<'PHP'
        use App\Shared\Mongo\MongoFactory;
        $timed = static function (string $url): float {
            $from = microtime(true);
            try {
                (new MongoFactory($url, getenv('MONGO_DB')))->create()->selectCollection('x')->findOne([]);
            } catch (MongoDB\Driver\Exception\Exception) {
                return microtime(true) - $from;
            }
            return 0.0;
        };
        failMongo(['find'], 2, ['blockConnection' => true, 'blockTimeMS' => 25_000]);
        try {
            $silent = $timed(getenv('MONGO_URL'));
        } finally {
            failMongo(['find'], 0, []);
        }
        return [MongoFactory::BOUNDS, $silent, $timed('mongodb://127.0.0.1:1')];
        PHP, example: '0008-query-parameters');
        self::assertSame(['serverSelectionTimeoutMS' => 5_000, 'serverSelectionTryOnce' => false, 'connectTimeoutMS' => 10_000, 'socketTimeoutMS' => 10_000], $bounds);
        // a read that gets no answer may be sent once more
        self::assertGreaterThan(9.5, $silent);
        self::assertLessThan(21.5, $silent);
        self::assertGreaterThan(4.5, $unreachable);
        self::assertLessThan(7, $unreachable);
        self::assertStringContainsString('no connection pool', (string) file_get_contents(dirname(__DIR__, 2) . '/README.md'));
    }

    // blueprint-test: R8-1.exhausted-pool-is-transient
    #[DataProvider('targets')]
    public function testNoConnectionOfTheReadStoreInTimeIsAnOutage(string $target): void
    {
        self::assertSame([['transient', 503, 'STORE_UNAVAILABLE'], 200], self::inApp($target, <<<'PHP'
        use App\Shared\Mongo\MongoFactory;
        $proxy = new Proxy(getenv('MONGO_URL'));
        boot();
        started();
        env('MONGO_URL', $proxy->url);
        $kernels = &Kit\kernels();
        $kernels = [];
        $proxy->freeze();
        $kind = judge(static fn () => (new MongoFactory($proxy->url, getenv('MONGO_DB')))->create()->selectCollection('x')->findOne([]))[0];
        $answer = get('/listing/find-companies');
        $proxy->thaw();
        // the driver tries a server that gave no answer again after 5 s
        until(static fn (): bool => get('/listing/find-companies')['status'] === 200, 10_000);
        return [[$kind, $answer['status'], $answer['body']['details']['errorCode'] ?? null], get('/listing/find-companies')['status']];
        PHP, example: self::SEARCH));
    }

    // blueprint-test: R3-4.live-index-conflict-is-misconfigured
    #[DataProvider('targets')]
    public function testAnIndexConflictOfARealStoreIsMisconfigured(string $target): void
    {
        self::assertSame([[86, 'misconfigured'], [85, 'misconfigured']], self::inApp($target, <<<'PHP'
        $rows = rows('conflicts');
        $rows->createIndex(['a' => 1], ['name' => 'by_a']);
        return array_map(static function (array $of) use ($rows): array {
            [$kind, , $error] = judge(static fn () => $rows->createIndex($of[0], ['name' => $of[1]]));
            return [$error?->getCode(), $kind];
        }, [[['b' => 1], 'by_a'], [['a' => 1], 'a_again']]);
        PHP));
    }

    // blueprint-test: R3-4.index-conflict-code-68-is-misconfigured
    #[DataProvider('targets')]
    public function testTheIndexConflict68IsMisconfigured(string $target): void
    {
        self::assertSame([68, 'misconfigured'], self::inApp($target, <<<'PHP'
        failMongo(['insert'], 1, ['errorCode' => 68]);
        [$kind, , $error] = judge(static fn () => rows('x')->insertOne(['a' => 1]));
        return [$error?->getCode(), $kind];
        PHP));
    }

    // blueprint-test: S4.api-healthcheck-needs-200
    #[DataProvider('targets')]
    public function testTheHealthcheckOfTheApiPassesOn200Only(string $target): void
    {
        $test = Yaml::parse(App::files('library', $target)['compose.yaml'])['services']['api']['healthcheck']['test'];
        self::assertSame('CMD', array_shift($test));
        [$ok, $away, $gone] = self::inApp($target, <<<'PHP'
        $run = static function (string $url) use ($input): int {
            $command = array_map(static fn (string $a): string => str_replace('http://127.0.0.1:8000', $url, $a), $input);
            assert($command !== $input);
            return proc_close(proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes));
        };
        return [$run(standIn(static fn (Wire $w) => $w->send(200, '{}'))), $run(standIn(static fn (Wire $w) => $w->send(503, '{}'))), $run('http://127.0.0.1:' . freePort())];
        PHP, $test);
        self::assertSame(0, $ok);
        self::assertNotSame(0, $away);
        self::assertNotSame(0, $gone);
    }

    // blueprint-test: S4.memos-are-bounded-and-cleared-whole
    #[DataProvider('targets')]
    public function testAFullMemoIsClearedWholeAndAnswersStayTheSame(string $target): void
    {
        self::assertSame([[50_000, 1, true, true, 2], [true, 200_000, 1, true, 2]], self::inApp($target, <<<'PHP'
        use App\Shared\Query\QueryEngine;
        use App\Shared\Query\Text;
        ini_set('memory_limit', '1G');
        $memo = static fn (string $class, string $name): ReflectionProperty => new ReflectionProperty($class, $name);
        $fresh = (new ReflectionMethod(Text::class, 'freshSortCopy'))->getClosure();
        $copies = $memo(Text::class, 'sortCopies');
        $size = static fn (ReflectionProperty $of): int => count($of->getValue());
        $name = static fn (int $i): string => 'Öl ' . $i;
        $copies->setValue(null, []);
        for ($i = 0; $i < Text::FOLDED_LIMIT; $i++) {
            Text::sortCopy($name($i));
        }
        $sort = [$size($copies)];
        $last = Text::sortCopy($name(Text::FOLDED_LIMIT)) === $fresh($name(Text::FOLDED_LIMIT));
        array_push($sort, $size($copies), $last, Text::sortCopy($name(0)) === $fresh($name(0)), $size($copies));

        $factor = (new ReflectionMethod(QueryEngine::class, 'factor'))->getClosure();
        $measure = (new ReflectionMethod(QueryEngine::class, 'matchFactor'))->getClosure();
        $factors = $memo(QueryEngine::class, 'factors');
        $search = ['typos' => [4, 8], 'prefix' => 3, 'memo' => 'it'];
        $word = ['word' => 'hammerwerk', 'synonyms' => [], 'factor' => 1.0];
        $factors->setValue(null, []);
        $first = $factor($search, $word, 'hammerwerke');
        // an entry is used while it is there: a changed one comes back
        $factors->setValue(null, array_map(static fn (): float => 7.0, $factors->getValue()));
        $seen = [$factor($search, $word, 'hammerwerke') === 7.0];
        for ($i = 1; $i < QueryEngine::FACTOR_LIMIT; $i++) {
            $factor($search, $word, 'wort' . $i);
        }
        $seen[] = $size($factors);
        $factor($search, $word, 'wort' . QueryEngine::FACTOR_LIMIT);
        $seen[] = $size($factors);
        $again = $factor($search, $word, 'hammerwerke');
        array_push($seen, $again === $first && $again === $measure($search, 'hammerwerk', 'hammerwerke') && $again > 0, $size($factors));
        return [$sort, $seen];
        PHP, example: self::SEARCH));
    }

    // blueprint-test: S5.independent-reads-run-together
    #[DataProvider('targets')]
    public function testTheIndependentReadsOfASearchRunTogether(string $target): void
    {
        // one command after the other is a step: words, then rows with the facets, then the whole page
        $steps = ['q=hammerwerk&districts=ML&branch=25' => 3, 'sort=distance&near=51,7&districts=ML' => 2, 'near=51,7&districts=ML' => 2, 'districts=ML' => 1];
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        foreach (['ML', 'OQ', 'SJ'] as $n => $district) {
            handOver('directory.company.listed', '/company/c' . $n, ['id' => 'c' . $n, 'slug' => 'c' . $n, 'name' => 'Hammerwerk', 'city' => 'Olda', 'district' => $district, 'branchCodes' => ['25'], 'branchTitles' => ['Lager'], 'description' => 'x', 'lat' => 51, 'lng' => 7 + $n, 'listedOn' => '2026-01-01'], $n + 1);
        }
        get('/listing/find-companies');
        return array_map(static function (string $request): array {
            get('/listing/find-companies?' . $request);
            watchReads();
            $answer = get('/listing/find-companies?' . $request);
            return [$answer['status'], count($answer['body']['facets'] ?? []), count(reads())];
        }, $input);
        PHP, array_keys($steps), self::SEARCH);
        foreach (array_values($steps) as $i => $count) {
            [$status, $facets, $asked] = $got[$i];
            self::assertSame(200, $status);
            self::assertGreaterThan(1, $facets);
            self::assertLessThanOrEqual($count, $asked, array_keys($steps)[$i]);
            self::assertGreaterThan(0, $asked);
        }
    }
}
