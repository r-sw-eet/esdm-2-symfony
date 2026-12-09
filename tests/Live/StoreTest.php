<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The event store module of a generated app: errors, silence, locks and shared transactions. */
final class StoreTest extends ProcessTestCase
{
    private const HELPERS = <<<'PHP'
    use App\Shared\EventStore\AppendQueue;
    use App\Shared\EventStore\DomainEvent;
    use App\Shared\EventStore\EventStore;
    use App\Shared\EventStore\EventStream;
    use App\Shared\EventStore\PooledSql;
    use App\Shared\EventStore\StoreConnection;
    $serve = static fn (Closure $answer) => env('ESDB_URL', standIn($answer));
    /** The feed of the app: a page after the cursor, then the stream. */
    $feeds = static function (int $waitMs = 60_000): array {
        $store = store();
        $stream = Kit\onPostgres() ? new EventStream($store) : new EventStream(Kit\connection());
        $stream->observe('/', -1);

        return $stream->take(100, $waitMs);
    };
    $boundary = [['type' => 'library.reader.reader-registered', 'data' => ['email' => 'a@x']]];
    $calls = static fn (): array => [
        'load' => static fn (): array => iterator_to_array(store()->load('/row/1'), false),
        'append' => static fn () => append('/row/2'),
        'query' => static fn () => store()->query($boundary),
        'head' => static fn () => store()->head(),
        'recent' => static fn () => store()->recent(50),
        'probe' => static fn () => store()->probe(),
        'feed' => $feeds,
    ];

    PHP;

    // blueprint-test: R3-9.probe-knows-the-store-by-its-token-answer
    public function testTheProbeKnowsTheStoreByItsAnswerToTheToken(): void
    {
        [$seen, $late, $paths] = self::onEsdb(<<<'PHP'
        $answers = [
            static fn (Wire $wire) => $wire->send(200, 'ok'),
            static fn (Wire $wire) => $wire->send(200, ['type' => 'something.else'], ['server' => 'EventSourcingDB/1.3.0']),
            static fn (Wire $wire) => $wire->send(200, VERIFIED),
            static fn (Wire $wire) => $wire->send(401, 'unauthorized'),
            static function (Wire $wire): void { $wire->open(); $wire->hold(); },
        ];
        $serve(static fn (Wire $wire) => $answers[nth('probe') - 1]($wire));
        $seen = array_map(static fn (): array => judge(static fn () => store()->probe()), $answers);
        return [array_column($seen, 0), $seen[4][1], array_values(array_unique(array_map(static fn (array $a): string => $a['method'] . ' ' . $a['path'], asked())))];
        PHP);
        self::assertSame(['misconfigured', 'misconfigured', 'passes', 'misconfigured', 'transient'], $seen);
        self::assertGreaterThanOrEqual(9_900, $late);
        self::assertLessThanOrEqual(12_000, $late);
        self::assertSame(['POST /api/v2/system/verify-token'], $paths);
    }

    // blueprint-test: R3-9.answers-are-classified-by-status-and-body
    public function testAnAnswerIsClassifiedByItsStatusAndItsBody(): void
    {
        self::assertSame(['conflict', 'fatal', 'misconfigured', 'transient', 'misconfigured', 'transient', 'transient', 'transient', 'fatal'], self::onEsdb(<<<'PHP'
        $answers = [
            [200, refusal('precondition-violated')], [200, refusal('event-schema-violated')], [200, refusal('capacity-exceeded')],
            [200, '{"type":"event","data":{"id":"1"}}' . "\n"], [401, 'unauthorized'], [429, 'slow down'],
            [503, 'away', ['server' => 'EventSourcingDB/1.3.0']], [503, 'away'], [400, 'bad request'],
        ];
        $serve(static fn (Wire $wire) => $wire->send(...$answers[nth('append') - 1]));
        return array_map(static function () use ($answers): string {
            [$kind, , $error] = judge(static fn () => append('/row/1'));

            return $error instanceof App\Shared\ConcurrencyViolation ? 'conflict' : $kind;
        }, $answers);
        PHP));
    }

    // blueprint-test: R14-1.answer-without-its-end-is-cut-off
    public function testAFiniteAnswerWithoutItsEndIsAnOutage(): void
    {
        $outage = array_fill_keys(['load', 'append', 'query', 'head', 'recent'], 'transient');
        // the newest event is known once it has come
        self::assertSame([$outage, array_replace($outage, ['head' => 'passes'])], self::onEsdb(<<<'PHP'
        $event = ['specversion' => '1.0', 'id' => '1', 'source' => 'https://it', 'subject' => '/row/1', 'type' => 'test.row.a', 'time' => '2026-01-01T00:00:00.000000000Z', 'datacontenttype' => 'application/json', 'data' => ['payload' => ['n' => 1], 'nimbusMeta' => ['correlationid' => 'c']], 'hash' => '0', 'predecessorhash' => '0'];
        $judged = static fn (): array => array_map(static fn (Closure $call): string => judge($call)[0], array_diff_key($calls(), ['probe' => 0, 'feed' => 0]));
        $serve(static fn (Wire $wire) => $wire->send(200, ''));
        $empty = $judged();
        $serve(static fn (Wire $wire, array $asked) => $wire->send(200, json_encode(str_ends_with($asked['path'], '/run-eventql-query') ? ['type' => 'row', 'data' => ['value' => $event]] : ['type' => 'event', 'data' => $event]) . "\n"));
        return [$empty, $judged()];
        PHP));
    }

    public function testAnErrorAsTheAnswerToTheProbeIsJudgedByItsCode(): void
    {
        self::assertSame(['transient', 'misconfigured', 'fatal', 'transient'], self::onEsdb(<<<'PHP'
        $answers = [refusal('server-shutting-down'), refusal('license-invalid'), refusal('something-new'), strtok(refusal('store-failed'), "\n")];
        $serve(static fn (Wire $wire) => $wire->send(200, $answers[nth('probe') - 1]));
        return array_map(static fn (): string => judge(static fn () => store()->probe())[0], $answers);
        PHP));
    }

    // blueprint-test: R14-1.write-ends-in-time-with-heartbeats
    public function testHeartbeatsDoNotKeepAWriteOpen(): void
    {
        $got = self::onEsdb(<<<'PHP'
        $serve(static function (Wire $wire): void {
            $wire->open();
            while (true) {
                $wire->line(['type' => 'heartbeat', 'data' => new stdClass()]);
                sleep(1);
            }
        });
        return together(array_map(static fn (Closure $call): Closure => static fn (): array => array_slice(judge($call), 0, 2), array_intersect_key($calls(), ['append' => 0, 'probe' => 0])));
        PHP);
        self::assertSame(['append', 'probe'], array_keys($got));
        self::assertSilent($got);
        self::assertLessThanOrEqual(13_000, max(array_column($got, 1)));
    }

    // blueprint-test: R14-1.dropped-write-is-sent-once
    public function testAWriteWhoseAnswerIsLostIsNotSentAgainByTheClient(): void
    {
        $rounds = ['close' => ['transient', 'passes', 'transient'], 'reset' => ['transient', 'passes', 'transient']];
        self::assertSame([$rounds, array_fill_keys(['/close/new', '/close/good', '/close/used', '/reset/new', '/reset/good', '/reset/used'], 1), 6, 4], self::onEsdb(<<<'PHP'
        $proxy = new Proxy(getenv('ESDB_URL'));
        $real = getenv('ESDB_URL');
        env('ESDB_URL', $proxy->url);
        $proxy->watch();
        $dropped = static function (string $subject, string $how) use ($proxy): string {
            $proxy->arm('HTTP/1.1 200', $how, 'store');

            return judge(static fn () => append($subject))[0];
        };
        $judged = [];
        foreach (['close', 'reset'] as $how) {
            $judged[$how] = [$dropped("/$how/new", $how), judge(static fn () => append("/$how/good"))[0], $dropped("/$how/used", $how)];
        }
        $taken = $proxy->taken();
        $sent = substr_count(implode('', array_column(array_filter($proxy->seen(), static fn (array $s): bool => $s[0] === 'client'), 1)), 'POST /api/v2/data/write-events');
        env('ESDB_URL', $real);
        return [$judged, array_count_values(array_column(events(), 'subject')), $sent, $taken];
        PHP));
    }

    public function testCallsThatWereReadToTheirEndShareOneConnection(): void
    {
        self::assertSame([array_fill(0, 10, ['passes', 'transient', 1, 1]), 1], self::onEsdb(<<<'PHP'
        $proxy = new Proxy(getenv('ESDB_URL'));
        env('ESDB_URL', $proxy->url);
        $refused = static fn (int $n): string => judge(static fn () => store()->append('/row/' . $n, [new DomainEvent('test.row.a', ['n' => $n])], 'c', onEventId: '999'))[0];
        $seen = [];
        foreach (range(1, 10) as $n) {
            $first = judge(static fn () => append('/row/' . $n, data: ['n' => $n]))[0];
            $seen[] = [$first, $refused($n), count(iterator_to_array(store()->load('/row/' . $n), false)), count(store()->query([['type' => 'test.row.a', 'data' => ['n' => $n]]]))];
        }
        return [$seen, $proxy->taken()];
        PHP));
    }

    // blueprint-test: R11-20.event-above-the-limit-of-the-store-is-413
    public function testABoundaryConditionThatIsTooLongForTheStoreIs413(): void
    {
        self::assertSame(['App\Shared\EventStore\EventTooLarge', 'query-too-long', 'App\Shared\EventStore\EventTooLarge', '413', 0], self::onEsdb(<<<'PHP'
        $clauses = [['type' => 'test.row.a', 'data' => ['n' => str_repeat('x', 110_000)]]];
        $write = judge(static fn () => store()->append('/row/1', [new DomainEvent('test.row.a', ['n' => 1])], 'c', condition: new App\Shared\EventStore\BoundaryCondition($clauses, 0, 'b')))[2];
        $read = judge(static fn () => store()->query($clauses))[2];
        return [$write::class, $write->getPrevious()->state, $read::class, $read->getPrevious()->state, count(events())];
        PHP));
    }

    // blueprint-test: R3-9.probe-passes-on-the-real-store
    public function testTheProbePassesOnTheRealStoreWithTheRightTokenOnly(): void
    {
        self::assertSame(['passes', 'misconfigured'], self::onEsdb(<<<'PHP'
        $probe = static fn (string $token): string => judge(static fn () => (new StoreConnection(getenv('ESDB_URL'), $token))->verify())[0];
        return [$probe(getenv('ESDB_API_TOKEN')), $probe('not-the-token')];
        PHP));
    }

    // blueprint-test: R3-9.ping-is-never-called
    public function testNeitherTheBootNorHealthCallsTheDeprecatedPing(): void
    {
        self::assertSame([0, 200, 'OK', true, true, []], self::onEsdb(<<<'PHP'
        $serve(static fn (Wire $wire, array $asked) => $wire->send(200, $asked['path'] === '/api/v2/system/verify-token' ? VERIFIED : END));
        exec('cd ' . escapeshellarg(Kit\kernel()->getProjectDir()) . ' && php bin/console app:boot --no-debug 2>&1', $output, $code);
        boot();
        started();
        $atBoot = count(asked());
        $health = get('/health');
        return [$code, $health['status'], $health['body']['status']['eventStore'], $atBoot > 0, count(asked()) > $atBoot, array_values(preg_grep('#/ping$|^/api/v1#', array_column(asked(), 'path')))];
        PHP, example: '0008-query-parameters'));
    }

    // blueprint-test: R3-1.other-store-errors-stay-errors
    public function testAStoreErrorOnAMutateIsNeverAnUnknownId(): void
    {
        $away = [503, 'SERVICE_UNAVAILABLE', 'STORE_UNAVAILABLE'];
        self::assertSame([[500, 'INTERNAL_SERVER_ERROR', 'INTERNAL_SERVER_ERROR'], $away, $away], self::onEsdb(<<<'PHP'
        $serve(static function (Wire $wire, array $asked): void {
            match (is_file(Kit\notes() . '.next') ? (int) file_get_contents(Kit\notes() . '.next') : -1) {
                0 => $wire->send(400, 'invalid event type'),
                1 => $wire->send(500, 'broken'),
                2 => $wire->reset(),
                default => $wire->send(200, $asked['path'] === '/api/v2/system/verify-token' ? VERIFIED : END),
            };
        });
        boot();
        started();
        return array_map(static function (int $next): array {
            file_put_contents(Kit\notes() . '.next', (string) $next);
            $answer = post('/orders/pay-order', ['id' => 'x1', 'paidAmount' => 5]);

            return [$answer['status'], $answer['body']['error'], $answer['body']['details']['errorCode']];
        }, [0, 1, 2]);
        PHP, example: 'orders'));
    }

    private const SCHEMAS = <<<'PHP'
    boot();
    started();
    $register = static fn (string $type) => Kit\connection()->write('/api/v2/data/register-event-schema', ['type' => $type, 'schema' => ['type' => 'object', 'properties' => ['payload' => ['type' => 'object', 'properties' => ['grade' => ['type' => 'string']], 'required' => ['grade']]], 'required' => ['payload']]]);

    PHP;

    // blueprint-test: P1002-14.schema-conflict-of-a-reaction-counts
    public function testASchemaConflictOfAReactionCountsAndHaltsAtThree(): void
    {
        self::assertSame([3, [3, true], 3, ['halted', 3, true]], self::onEsdb(self::SCHEMAS . <<<'PHP'
        $register('library.fine.fine-charged');
        $register('library.copy.copy-added');
        base(['outbox' => [CHARGE]]);
        $engine = new App\Shared\Process\Engine([new App\Process\LoanWatchProcess()], database(), Kit\commands(), static fn () => null, static fn (): int => store()->head());
        for ($i = 0; $i < 6; $i++) {
            dispatch($engine);
            advance(60_000);
        }
        $instance = record();
        $title = ['id' => 't1', 'title' => 'T', 'authors' => 'A', 'isbn' => 'i', 'year' => 2020, 'subjects' => ['S'], 'genre' => 'g', 'branch' => 'b', 'lat' => 1, 'lng' => 2, 'inventoryNumber' => 'n', 'shelfMark' => 's'];
        $pid = feed('policy_stock_first_copy_1');
        append('/title/t1', 'library.title.title-cataloged', $title);
        $status = until(static fn (): ?array => (status('policy_stock_first_copy_1')['state'] ?? null) === 'halted' ? status('policy_stock_first_copy_1') : null);
        stop($pid);
        $sent = array_count_values(array_column(sent(), 'type'));
        return [$sent['library.fine.charge-fine'] ?? 0, [$instance['halted']['attempts'] ?? null, str_contains($instance['halted']['error'] ?? '', 'schema')], $sent['library.copy.add-copy'] ?? 0,
            [$status['state'], $status['attempts'], str_contains($status['error'], 'schema')]];
        PHP));
    }

    // blueprint-test: P1002-14.schema-conflict-is-not-a-lost-race
    public function testASchemaConflictOfACommandIsOneAppendAndA500(): void
    {
        self::assertSame([500, 'INTERNAL_SERVER_ERROR', 1], self::onEsdb("\$proxy = new Proxy(getenv('ESDB_URL'));\nenv('ESDB_URL', \$proxy->url);\n" . self::SCHEMAS . <<<'PHP'
        $register('library.fine.fine-charged');
        $proxy->watch();
        $answer = post('/fines/charge-fine', ['id' => 'f1', 'loanId' => 'l1', 'readerId' => 'r1', 'amount' => 200]);
        return [$answer['status'], $answer['body']['error'], count(array_filter($proxy->seen(), static fn (array $s): bool => $s[0] === 'client' && str_contains($s[1], '/api/v2/data/write-events')))];
        PHP));
    }

    // blueprint-test: S4.silent-eventsourcingdb-ends-the-call
    public function testASilentEventSourcingDbEndsEveryCallAfterTenSeconds(): void
    {
        $got = self::onEsdb(<<<'PHP'
        $serve(static fn (Wire $wire) => $wire->hold());
        return together(array_map(static fn (Closure $call): Closure => static fn (): array => array_slice(judge($call), 0, 2), $calls()));
        PHP);
        self::assertSame(['load', 'append', 'query', 'head', 'recent', 'probe', 'feed'], array_keys($got));
        self::assertSilent($got);
    }

    // blueprint-test: S4.silent-eventsourcingdb-ends-the-call
    public function testAQuietFeedOfARealEventSourcingDbStaysOpenOnItsHeartbeats(): void
    {
        self::assertSame([0, true, 1], self::onEsdb(<<<'PHP'
        boot();
        $stream = new EventStream(Kit\connection());
        $stream->observe('/', -1);
        $from = microtime(true);
        $quiet = count($stream->take(100, 25_000));
        $waited = microtime(true) - $from >= 25;
        append('/row/1');
        return [$quiet, $waited, count($stream->take(100, 5_000))];
        PHP));
    }

    // blueprint-test: S4.silent-postgres-ends-the-call
    public function testAPostgresThatFallsSilentEndsTheCallAndTheNextOnesWork(): void
    {
        $got = self::onPostgres(<<<'PHP'
        $proxy = new Proxy(getenv('DATABASE_URL'));
        env('DATABASE_URL', $proxy->url);
        boot();
        append('/row/1');
        $calls = $calls() + ['verify' => static fn () => store()->verify()];
        // every call finds an open connection: a new one would end at the shorter bound of the handshake
        $twice = static fn (string $name): Closure => static function () use ($name, $calls, $proxy): array {
            $silent = array_slice(judge($calls[$name]), 0, 2);
            Kit\note('silent ' . $name);
            until(static fn (): bool => is_file(Kit\notes() . '.thawed'), 60_000);

            return [...$silent, judge($calls[$name])[0]];
        };
        Kit\beside(static function () use ($proxy, $calls): void {
            until(static fn (): bool => count(array_filter(noted(), static fn (string $l): bool => str_starts_with($l, 'silent'))) === count($calls), 60_000);
            $proxy->thaw();
            touch(Kit\notes() . '.thawed');
        });
        return together(array_map($twice, array_combine(array_keys($calls), array_keys($calls))), static function (string $name) use ($calls): void {
            // the feed takes its three connections in turn
            for ($i = 0; $i < EventStore::FEED_CONNECTIONS; $i++) {
                $calls[$name]();
            }
        }, static fn () => $proxy->freeze());
        PHP);
        self::assertSame(array_fill_keys(['load', 'append', 'query', 'head', 'recent', 'probe', 'feed', 'verify'], 'passes'), array_map(static fn (array $r): string => $r[2], $got));
        self::assertSilent($got);
    }

    // blueprint-test: S4.silent-postgres-ends-the-schema-change
    public function testASchemaChangeThatPostgresDoesNotAnswerEndsAsAnOutage(): void
    {
        [$kind, $ms, $passed, $stored] = self::onPostgres(<<<'PHP'
        $proxy = new Proxy(getenv('DATABASE_URL'));
        env('DATABASE_URL', $proxy->url);
        $proxy->arm('CREATE TABLE', 'freeze');
        [$kind, $ms] = judge(static fn () => store()->setup());
        $proxy->thaw();
        boot();
        append('/row/1');
        return [$kind, $ms, $proxy->hits(), count(events())];
        PHP);
        self::assertSame(['transient', 1, 1], [$kind, $passed, $stored]);
        self::assertGreaterThanOrEqual(19_900, $ms);
        self::assertLessThan(35_000, $ms);
    }

    // blueprint-test: S3-store.lost-answer-is-not-sent-again
    public function testABatchWhoseAnswerIsLostIsNotSentAgain(): void
    {
        self::assertSame([1, ['passes', 'transient', 'transient'], ['/row/0', '/row/1', '/row/2', '/row/3', '/row/4']], self::onPostgres(<<<'PHP'
        boot();
        $proxy = new Proxy(getenv('DATABASE_URL'));
        $store = store()->servedOn(new PooledSql($proxy->url, 10));
        $queue = new AppendQueue($store);
        $add = static fn (int $n) => EventStore::raise($queue->append($store->item('/row/' . $n, [['test.row.a', '{}']], 'c')));
        $add(0);
        // the first append is under way alone, so the next two share a transaction; its answer names two results
        $proxy->arm('[null, null', 'reset', 'store');
        $ends = array_map(static function (int $n) use ($add): Amp\Future {
            $end = Amp\async(static fn (): string => judge(static fn () => $add($n))[0]);
            if ($n === 1) {
                Amp\delay(0);
            }

            return $end;
        }, [1, 2, 3]);
        $ends = array_map(static fn (Amp\Future $end): string => $end->await(), $ends);
        $add(4);
        return [$proxy->hits(), $ends, array_column(sql('SELECT subject FROM eventstore ORDER BY id'), 'subject')];
        PHP));
    }

    // blueprint-test: S3-store.answer-after-a-broken-one-is-whole
    public function testTheAnswerAfterOneThatBrokeOffBetweenTwoRowsIsWhole(): void
    {
        $got = self::onPostgres(<<<'PHP'
        $proxy = new Proxy(getenv('DATABASE_URL'));
        env('DATABASE_URL', $proxy->url);
        boot();
        for ($n = 1; $n <= 3; $n++) {
            store()->append('/reader/1', [new DomainEvent('library.reader.reader-registered', ['id' => '1', 'email' => 'a@x', 'n' => $n])], 'c');
        }
        $ids = static fn (iterable $events): array => array_map(static fn (StoredEvent|array $e): int => (int) (is_array($e) ? $e['id'] : $e->id), [...$events]);
        $calls = [
            'load' => static fn (): array => $ids(store()->load('/reader/1')),
            'feed' => static fn (): array => $ids($feeds()),
            'boundary' => static fn (): array => $ids(store()->query($boundary)),
            'recent' => static fn (): int => count(store()->recent(3)),
            'head' => static fn (): int => store()->head(),
            'append' => static fn (): ?string => append('/row/2'),
        ];
        $answers = [];
        foreach ($calls as $name => $call) {
            // on the connection that the next call has too: the feed has its own
            $proxy->breakAfterRow(2);
            $answers[$name] = [judge($name === 'feed' ? $call : $calls['load'])[0], $call()];
        }
        return [$answers, $proxy->hits()];
        PHP);
        self::assertSame([
            ['load' => ['transient', [1, 2, 3]], 'feed' => ['transient', [1, 2, 3]], 'boundary' => ['transient', [1, 2, 3]], 'recent' => ['transient', 3], 'head' => ['transient', 3], 'append' => ['transient', null]],
            6,
        ], $got);
    }

    // blueprint-test: S4.append-waits-for-the-lock-up-to-20-seconds
    #[Group('full')]
    public function testAnAppendWaitsForTheLockUpTo20Seconds(): void
    {
        [$short, $long, $stored] = self::onPostgres(<<<'PHP'
        boot();
        $behind = static function (int $seconds): array {
            $pid = Kit\beside(static function () use ($seconds): void {
                change('BEGIN; SELECT pg_advisory_xact_lock(4711);');
                note('held ' . $seconds);
                change('SELECT pg_sleep(' . $seconds . '); COMMIT');
            });
            until(static fn (): bool => in_array('held ' . $seconds, noted(), true));
            $seen = judge(static fn () => append('/row/' . $seconds));
            pcntl_waitpid($pid, $status);

            return [$seen[0], $seen[1] / 1000];
        };
        return [$behind(13), $behind(60), sql("SELECT count(*) AS n FROM eventstore WHERE subject = '/row/13'")[0]['n']];
        PHP);
        self::assertSame(['passes', 'transient', 1], [$short[0], $long[0], $stored]);
        self::assertGreaterThan(12, $short[1]);
                self::assertGreaterThanOrEqual(19.9, $long[1]);
        self::assertLessThan(35, $long[1]);
    }

    // blueprint-test: S3-store.real-store-errors-are-classified
    public function testTheErrorsOfARealPostgresAreClassified(): void
    {
        self::assertSame(['fatal', 'fatal', 'misconfigured', 'misconfigured', 'misconfigured', 'transient'], self::onPostgres(<<<'PHP'
        change('CREATE TABLE probe (n integer NOT NULL)');
        $url = getenv('DATABASE_URL');
        $run = static fn (string $url, string $sql): Closure => static fn () => (new PooledSql($url, 1))->rows($sql);
        $killed = static function () use ($run, $url): void {
            Kit\beside(static function (): void {
                until(static fn (): bool => sql("SELECT count(*) AS n FROM pg_stat_activity WHERE query = 'SELECT pg_sleep(20)'")[0]['n'] > 0);
                change("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE query = 'SELECT pg_sleep(20)'");
            });
            $run($url, 'SELECT pg_sleep(20)')();
        };
        $calls = [
            $run($url, "INSERT INTO probe VALUES ('text')"), $run($url, 'INSERT INTO probe VALUES (NULL)'), $run(preg_replace('#:[^:@/]+@#', ':wrong@', $url), 'SELECT 1'),
            $run(preg_replace('#/[^/]+$#', '/nowhere', $url), 'SELECT 1'), $run($url, 'SELECT * FROM not_there'), $killed,
        ];
        return array_map(static fn (Closure $call): string => judge($call)[0], $calls);
        PHP));
    }

    // blueprint-test: S3-store.appends-share-transactions
    public function testAppendsShareTransactionsAndFailAlone(): void
    {
        self::shared(64, 32);
    }

    // blueprint-test: S3-store.appends-hold-under-load
    #[Group('full')]
    public function testThreeHundredAndTwentyAppendsAtOnceHold(): void
    {
        self::shared(320, 80);
    }

    private static function shared(int $count, int $most): void
    {
        $got = self::onPostgres(<<<'PHP'
        boot();
        change('CREATE TABLE transactions (id text);
            CREATE FUNCTION note() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN INSERT INTO transactions VALUES (pg_current_xact_id()::text); RETURN NULL; END $$;
            CREATE TRIGGER note AFTER INSERT ON eventstore FOR EACH STATEMENT EXECUTE FUNCTION note()');
        $store = store()->servedOn(new PooledSql(getenv('DATABASE_URL'), 10));
        $queue = new AppendQueue($store);
        $one = static fn (string $subject, string $data, ?string $precondition = null): Amp\Future => Amp\async(static function () use ($queue, $store, $subject, $data, $precondition): string {
            $result = $queue->append($store->item($subject, [['test.row.a', $data]], 'c', $precondition));

            return $result === null ? 'stored' : ($result['state'] === 'ES409' ? $result['message'] : $result['state']);
        });
        $same = static fn (int $i): bool => $i % 8 === 0 && $i < 64;
        // PostgreSQL has no NUL in a jsonb text
        $ends = array_map(static fn (int $i): Amp\Future => $same($i) ? $one('/row/same', '{}', 'pristine') : $one($i === 5 ? '/row/nul' : '/row/r' . $i, $i === 5 ? '{"text": "a\u0000b"}' : '{}'), range(0, $input - 1));
        $ends = array_map(static fn (Amp\Future $end): string => $end->await(), $ends);
        $creates = array_count_values(array_filter($ends, $same, ARRAY_FILTER_USE_KEY));
        $others = array_unique(array_filter($ends, static fn (int $i): bool => !$same($i) && $i !== 5, ARRAY_FILTER_USE_KEY));
        ksort($creates);
        return ['commits' => sql('SELECT count(DISTINCT id) AS n FROM transactions')[0]['n'], 'same' => $creates, 'nul' => $ends[5], 'others' => array_values($others), 'chain' => store()->verify()];
        PHP, $count);
        self::assertLessThanOrEqual($most, $got['commits']);
        unset($got['commits']);
        self::assertSame(['same' => ['SUBJECT_NOT_PRISTINE' => 7, 'stored' => 1], 'nul' => '22P05', 'others' => ['stored'], 'chain' => ['intact' => true, 'brokenAt' => null, 'checked' => $count - 8, 'unchecked' => 0]], $got);
    }

    // blueprint-test: S5.postgres-append-is-one-round-trip
    public function testAnAppendIsOneRoundTrip(): void
    {
        self::assertSame([['client', 'store'], 13], self::onPostgres(<<<'PHP'
        boot();
        $real = getenv('DATABASE_URL');
        $proxy = new Proxy($real);
        env('DATABASE_URL', $proxy->url);
        for ($i = 0; $i < 12; $i++) {
            append('/row/0');
        }
        $listener = new App\Shared\EventStore\DeadlineConnection($real);
        $listener->wait('eventstore', 1);
        $proxy->watch();
        append('/row/1');
        $turns = [];
        foreach ($proxy->seen() as [$from]) {
            if (end($turns) !== $from) {
                $turns[] = $from;
            }
        }
        // the news comes once the event can be read
        $listener->wait('eventstore', 10_000);
        return [$turns, (int) $listener->rows('SELECT max(id) AS n FROM eventstore')[0]['n']];
        PHP));
    }

    // blueprint-test: S5.each-command-is-one-write-request
    public function testEveryCommandOfAPolicyIsAWriteRequestOfItsOwn(): void
    {
        self::assertSame([[1, 1, 1, 1, 1], [0, 2, 4], [1, 3]], self::onEsdb(<<<'PHP'
        $proxy = new Proxy(getenv('ESDB_URL'));
        env('ESDB_URL', $proxy->url);
        boot();
        started();
        foreach (['r1', 'r2'] as $id) {
            append('/reader/' . $id, 'library.reader.reader-registered', ['id' => $id, 'name' => 'R', 'email' => $id . '@example.org']);
            append('/reader/' . $id, 'library.reader.card-issued', ['id' => $id, 'cardNumber' => 'c', 'validUntil' => '2027-01-01']);
        }
        foreach (['r1', 'r2', 'r1', 'r2', 'r1'] as $i => $reader) {
            append('/fine/f' . $i, 'library.fine.fine-charged', ['id' => 'f' . $i, 'loanId' => 'l', 'readerId' => $reader, 'amount' => 1]);
        }
        $charged = array_map(static fn (StoredEvent $e): string => $e->id, events('library.fine.fine-charged'));
        $proxy->watch();
        $pid = feed('policy_block_on_fee_1');
        settled('policy_block_on_fee_1');
        stop($pid);
        $text = implode('', array_column(array_filter($proxy->seen(), static fn (array $s): bool => $s[0] === 'client'), 1));
        $requests = array_values(array_filter(preg_split('#(?:POST|QUERY) (?=/api/)#', $text), static fn (string $r): bool => str_starts_with($r, '/api/v2/data/write-events')));
        $of = static fn (string $id): array => array_values(array_map(static fn (string $r): int => array_search(preg_replace('/^.*policy_block_on_fee_1:(\d+):0.*$/s', '$1', $r), $charged, true), array_filter($requests, static fn (string $r): bool => str_contains($r, '"/reader/' . $id . '"'))));
        return [array_map(static fn (string $r): int => substr_count($r, '"type":"library.reader.reader-blocked"'), $requests), $of('r1'), $of('r2')];
        // a reader may be blocked again, so each event leads to a write
        PHP, edits: [['file' => 'model/reader.statemachine.yaml', 'from' => '{ command: block-reader, from: [active] }', 'to' => '{ command: block-reader, from: [active, blocked] }']]));
    }

    // blueprint-test: R8-14.idle-transaction-loses-the-append-lock
    public function testAProcessThatStandsStillInATransactionLosesTheAppendLock(): void
    {
        [$ms, $next] = self::onPostgres(<<<'PHP'
        boot();
        $got = together([
            'holder' => static function (): string {
                until(static fn (): bool => in_array('booted', noted(), true));
                // the connection the app appends on
                $link = App\Shared\EventStore\DeadlineConnection::open(getenv('DATABASE_URL'), 5_000, 20_000);
                $link->query('BEGIN');
                $link->query('SELECT pg_advisory_xact_lock(4711)');
                note('held');
                until(static fn (): bool => in_array('done', noted(), true), 40_000);

                return judge(static fn () => append('/row/2'))[0];
            },
            'other' => static function (): array {
                store()->head();
                note('booted');
                until(static fn (): bool => in_array('held', noted(), true));
                $seen = judge(static fn () => append('/row/1'));
                note('done');

                return array_slice($seen, 0, 2);
            },
        ]);
        return [$got['other'][0] === 'passes' ? $got['other'][1] : $got, $got['holder']];
        PHP);
        self::assertSame('passes', $next);
        self::assertGreaterThanOrEqual(1_000, $ms);
        self::assertLessThan(20_000, $ms);
    }

    /** An event may have empty data; the answer of the store server keeps it an object. */
    public function testAnEventWithEmptyDataPassesTheStoreServer(): void
    {
        self::assertSame([[], '', 1], self::onPostgres(<<<'PHP'
        boot();
        env('EVENTSTORE_SERVER', Kit\notes() . '.sock');
        $served = store();
        Kit\beside(static fn () => App\Shared\EventStore\StoreServer::serve(getenv('EVENTSTORE_SERVER'), $served));
        until(static fn (): bool => file_exists(getenv('EVENTSTORE_SERVER')));
        $store = new EventStore(new StoreConnection(getenv('DATABASE_URL'), getenv('EVENTSTORE_SERVER')), 'https://it');
        $store->append('/row/1', [new DomainEvent('test.row.a', [])], '');
        [$event] = iterator_to_array($store->load('/row/1'), false);
        return [$event->payload, $event->correlationId, $store->head()];
        PHP));
    }

    /** @param array<string, array{0: string, 1: float}> $got the classification and the time of each call */
    private static function assertSilent(array $got): void
    {
        foreach ($got as $name => [$kind, $ms]) {
            self::assertSame('transient', $kind, $name);
            self::assertGreaterThanOrEqual(9_900, $ms, $name);
            self::assertLessThan($name === 'append' ? 35_000 : 19_000, $ms, $name);
        }
    }

    /** @param list<array<string, mixed>> $edits */
    private static function onEsdb(string $body, string $example = 'library', array $edits = []): mixed
    {
        return self::process(App::ESDB, self::HELPERS . $body, example: $example, edits: $edits);
    }

    private static function onPostgres(string $body, mixed $input = null): mixed
    {
        return self::process(App::POSTGRES, self::HELPERS . $body, $input);
    }

    /** The first write to a missing collection would wait for the disk, and every lane behind it. */
    #[DataProvider('targets')]
    public function testTheBootMakesTheCollectionsWithoutAnIndex(string $target): void
    {
        $made = static fn (string $example): array => self::inApp($target, <<<'PHP'
        $names = static fn (): array => array_values(array_filter(iterator_to_array(database()->listCollectionNames(), false), static fn (string $name): bool => preg_match('/_vocabulary$|_deleted$|^inbound_calls$/', $name) === 1));
        $before = $names();
        for ($i = 0, $codes = []; $i < 2; $i++) {
            exec('cd ' . escapeshellarg(Kit\kernel()->getProjectDir()) . ' && php bin/console app:boot --no-debug 2>&1', $output, $codes[$i]);
        }
        return [$before, $codes, $names()];
        PHP, example: $example);
        foreach (['0009-search-index' => '_vocabulary', '0007-dynamic-consistency-boundary' => '_deleted', '0010-external-systems' => 'inbound_calls'] as $example => $end) {
            [$before, $codes, $after] = $made($example);
            self::assertSame([[], [0, 0], true], [$before, $codes, (bool) preg_grep('/' . $end . '$/', $after)], $example);
        }
    }
}
