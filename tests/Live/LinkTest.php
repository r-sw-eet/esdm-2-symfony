<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\Group;

/** The connections to PostgreSQL, and what the server, its settings and other releases do to them. */
final class LinkTest extends LiveTestCase
{
    // blueprint-test: R10-22.added-column-disturbs-no-running-app
    public function testAnAddedColumnDisturbsNoRunningApp(): void
    {
        $got = self::inApp(App::POSTGRES, <<<'PHP'
        prepare();
        $pid = subscribe(static fn (StoredEvent $e) => note('run ' . $e->id));
        $subjects = array_map(static fn (int $n): string => '/row/' . $n, range(1, 60));
        array_map(append(...), $subjects);
        $api = store()->servedOn(new App\Shared\EventStore\PooledSql(getenv('DATABASE_URL'), 10));
        $read = static function () use ($api, $subjects): array {
            $found = Amp\Future\await(array_map(static fn (string $subject): Amp\Future => Amp\async(static fn (): array => $api->answer('load', [$subject])), $subjects));
            ksort($found);

            return array_map(static fn (array $events): array => array_column($events, 'subject'), $found);
        };
        $read();
        $api->answer('recent', [10]);
        $api->verify();
        $read();
        untilState('running', store()->head());
        change("ALTER TABLE eventstore ADD COLUMN later text NOT NULL DEFAULT 'x'");
        $same = $read() === array_map(static fn (string $s): array => [$s], $subjects);
        $others = [count($api->answer('recent', [10])), $api->verify()['intact']];
        append('/row/61');
        untilState('running', store()->head());
        stop($pid);
        return [$same, $others, count(noted()), preg_grep('/retries/', logged())];
        PHP);
        self::assertSame([true, [10, true], 61, []], $got);
    }

    // blueprint-test: R11-5.silent-connections-are-replaced
    public function testSilentConnectionsAreReplaced(): void
    {
        $got = self::inApp(App::POSTGRES, <<<'PHP'
        prepare();
        $proxy = new Proxy(getenv('DATABASE_URL'));
        env('DATABASE_URL', $proxy->url);
        $pid = subscribe(static fn (StoredEvent $e) => note('run ' . $e->id));
        Kit\besideStore();
        change("INSERT INTO eventstore (source, subject, type, payload, correlation_id) VALUES ('https://it', '/row/1', 'test.row.a', '{\"n\": 1}', 'c')");
        until(static fn (): bool => noted() !== []);
        // the feed takes its connections in turn
        usleep(5_000_000);
        $proxy->mute();
        change("INSERT INTO eventstore (source, subject, type, payload, correlation_id) VALUES ('https://it', '/row/2', 'test.row.a', '{\"n\": 2}', 'c')");
        $from = microtime(true);
        $states = [];
        until(static function () use (&$states): bool {
            $states[status()['state']] = true;
            return count(noted()) === 2;
        }, 40_000);
        $seconds = microtime(true) - $from;
        stop($pid);
        return [$seconds, isset($states['halted'])];
        PHP);
        self::assertLessThan(20, $got[0]);
        self::assertFalse($got[1]);
    }

    /** The calls of an api share a pool, so one that met the silence must not leave it to the next ones. */
    // blueprint-test: R11-5.silent-connections-are-replaced
    public function testOneCallThatMetTheSilenceRenewsThePool(): void
    {
        self::assertSame([['transient'], 5, true], self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        $proxy = new Proxy(getenv('DATABASE_URL'));
        $pool = new App\Shared\EventStore\PooledSql($proxy->url, 5);
        $five = static fn (): array => Amp\Future\await(array_map(static fn (): Amp\Future => Amp\async(static fn (): array => $pool->rows('SELECT pg_sleep(0.2)')), range(1, 5)));
        $five();
        $open = $pool->connections();
        $proxy->mute();
        $first = judge(static fn () => $pool->rows('SELECT 1', [], 1000));
        $from = microtime(true);
        $five();
        return [[$first[0]], $open, microtime(true) - $from < 5];
        PHP));
    }

    /** Waits that are longer than the deadline, so a given up connection still has its place. */
    public function testGivenUpConnectionsCountUntilTheServerEndsThem(): void
    {
        [$first, $second, $most, $after] = self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        append('/row/1');
        $holder = Kit\pdo(getenv('DATABASE_URL'));
        $holder->exec('BEGIN; LOCK TABLE eventstore IN ACCESS EXCLUSIVE MODE;');
        $api = store()->servedOn(new App\Shared\EventStore\PooledSql(getenv('DATABASE_URL'), 10));
        $open = static fn (): int => (int) sql("SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND (query LIKE '%WHERE subject = %' OR query LIKE '%set_config%') AND pid <> pg_backend_pid()")[0]['n'];
        $most = 0;
        $watch = Revolt\EventLoop::repeat(0.2, static function () use (&$most, $open): void { $most = max($most, $open()); });
        $round = static fn (): array => array_count_values(Amp\Future\await(array_map(
            static fn (): Amp\Future => Amp\async(static fn (): string => judge(static fn () => $api->answer('load', ['/row/1']))[0]),
            range(1, 25),
        )));
        $seen = [$round(), $round()];
        $holder->exec('ROLLBACK');
        Amp\delay(1.5);
        $after = $round();
        Revolt\EventLoop::cancel($watch);
        return [...$seen, $most, $after];
        PHP);
        self::assertSame([['transient' => 25], ['transient' => 25], ['passes' => 25]], [$first, $second, $after]);
        self::assertGreaterThanOrEqual(10, $most);
        self::assertLessThanOrEqual(11, $most);
    }

    // blueprint-test: R11-5.server-ends-what-was-given-up
    public function testTheServerEndsWhatWasGivenUp(): void
    {
        [$load, $append, $cleared, $stored, $next] = self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        append('/row/1');
        $holder = Kit\pdo(getenv('DATABASE_URL'));
        $holder->exec("SET application_name = 'the test'; BEGIN; LOCK TABLE eventstore IN ACCESS EXCLUSIVE MODE;");
        $timed = static fn (Closure $call): Closure => static function () use ($call): array {
            $from = microtime(true);
            $kind = judge($call)[0];

            return [$kind, microtime(true) - $from];
        };
        [$load, $append] = together([
            $timed(static fn () => iterator_to_array(store()->load('/row/1'))),
            $timed(static fn () => append('/row/2')),
        ]);
        $watch = Kit\pdo(getenv('DATABASE_URL'));
        $from = microtime(true);
        until(static fn (): bool => (int) $watch->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'")->fetchColumn() === 0);
        $cleared = microtime(true) - $from;
        $holder->exec('ROLLBACK');
        sleep(5);
        $stored = (int) $watch->query('SELECT count(*) FROM eventstore')->fetchColumn();
        return [$load, $append, $cleared, $stored, judge(static fn () => append('/row/2'))[0]];
        PHP);
        self::assertSame(['transient', 'transient', 1, 'passes'], [$load[0], $append[0], $stored, $next]);
        self::assertThat($load[1], self::logicalAnd(self::greaterThan(9.9), self::lessThan(19)));
        self::assertThat($append[1], self::logicalAnd(self::greaterThan(19.9), self::lessThan(35)));
        self::assertLessThan(10, $cleared);
    }

    // blueprint-test: R11-5.replaced-connections-do-not-pile-up
    public function testReplacedConnectionsDoNotPileUp(): void
    {
        [$seconds, $left] = self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        append('/row/1');
        $proxy = new Proxy(getenv('DATABASE_URL'));
        $api = store()->servedOn(new App\Shared\EventStore\PooledSql($proxy->url, 10));
        $watch = Kit\pdo(getenv('DATABASE_URL'));
        $mine = (int) $watch->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database()")->fetchColumn();
        $go = true;
        $passed = 0;
        $caller = static function () use ($api, &$go, &$passed): void {
            while ($go) {
                if (judge(static fn () => $api->answer('load', ['/row/1']))[0] === 'passes') {
                    $passed++;
                } else {
                    Amp\delay(0.05);
                }
            }
        };
        $callers = array_map(static fn (): Amp\Future => Amp\async($caller), range(1, 60));
        $seconds = [];
        for ($round = 0; $round < 5; $round++) {
            Amp\delay(0.5);
            $proxy->mute();
            Amp\delay(0.3);
            $passed = 0;
            for ($from = microtime(true); $passed === 0 && microtime(true) - $from < 40;) {
                Amp\delay(0.05);
            }
            $seconds[] = microtime(true) - $from;
        }
        $go = false;
        Amp\Future\await($callers);
        $proxy->cutSilent();
        Amp\delay(30);
        return [$seconds, (int) $watch->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database()")->fetchColumn() - $mine];
        PHP);
        self::assertLessThan(30, max($seconds));
        self::assertLessThanOrEqual(10, $left);
    }

    // blueprint-test: R11-5.long-schema-change-is-completed
    #[Group('full')]
    public function testASchemaChangeMayTakeLongerThanADeadline(): void
    {
        self::withApp(App::POSTGRES, static function (App $app): void {
            $app->ask(self::KIT . <<<'PHP'
            prepare();
            foreach ([1, 2, 3] as $n) {
                append('/row/' . $n);
            }
            store()->close();
            change('DROP INDEX eventstore_causation_idx');
            change('CREATE FUNCTION slow_change() RETURNS event_trigger LANGUAGE plpgsql AS $$ BEGIN PERFORM pg_sleep(25); END $$');
            change('CREATE EVENT TRIGGER slow_change ON ddl_command_end EXECUTE FUNCTION slow_change()');
            PHP);
            $worker = $app->worker();
            $from = microtime(true);
            $there = static fn (): bool => $app->ask(self::KIT . "return sql(\"SELECT count(*) AS n FROM pg_indexes WHERE indexname = 'eventstore_causation_idx'\")[0]['n'] > 0 && is_file(getenv('OPS_HEARTBEAT'));");
            while (!$there() && microtime(true) - $from < 120) {
                sleep(1);
            }
            self::assertLessThan(120, microtime(true) - $from, $worker->log());
            self::assertGreaterThan(24, microtime(true) - $from);
            self::assertTrue($worker->running(), $worker->log());
            $worker->stop();
        });
    }

    // blueprint-test: R11-5.read-only-server-is-left
    public function testAServerThatTakesNoWritesIsLeft(): void
    {
        $got = self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        append('/row/0');
        $name = sql('SELECT current_database() AS name')[0]['name'];
        change('ALTER DATABASE "' . $name . '" SET default_transaction_read_only = on');
        change('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()');
        usleep(200_000);
        $add = static fn (int $n): string => judge(static fn () => append('/row/' . $n))[0];
        $during = array_map($add, range(1, 4));
        change('ALTER DATABASE "' . $name . '" RESET default_transaction_read_only');
        $after = array_map($add, range(5, 7));
        return [$during, array_slice($after, 1), (int) sql("SELECT count(*) AS n FROM eventstore WHERE subject IN ('/row/6', '/row/7')")[0]['n']];
        PHP);
        self::assertSame([array_fill(0, 4, 'transient'), ['passes', 'passes'], 2], $got);
    }

    // blueprint-test: R11-8.other-isolation-default-of-the-database
    public function testAnotherIsolationDefaultOfTheDatabaseChangesNothing(): void
    {
        $got = self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        store()->close();
        change('ALTER DATABASE "' . sql('SELECT current_database() AS name')[0]['name'] . "\" SET default_transaction_isolation = 'repeatable read'");
        change('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()');
        $write = static fn (string $who): Closure => static function () use ($who): int {
            $passed = 0;
            for ($n = 0; $n < 150; $n++) {
                append('/own/' . $who . $n);
                try {
                    store()->append('/shared/' . $n, [new App\Shared\EventStore\DomainEvent('test.row.a', ['n' => $n])], 'c', App\Shared\EventStore\EventStore::PRISTINE);
                    $passed++;
                } catch (App\Shared\SubjectNotPristine | App\Shared\ConcurrencyViolation) {
                }
            }
            return $passed;
        };
        $passed = together(['a' => $write('a'), 'b' => $write('b')], static fn () => store()->head());
        return [$passed['a'] + $passed['b'], (int) sql("SELECT count(*) AS n FROM eventstore WHERE subject LIKE '/shared/%'")[0]['n'], ops('verify')['code']];
        PHP);
        self::assertSame([150, 150, 0], $got);
    }

    // blueprint-test: R11-11.wait-in-the-queue-counts
    #[Group('full')]
    public function testTheWaitInTheQueueCounts(): void
    {
        $got = self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        started();
        env('EVENTSTORE_SERVER', Kit\notes() . '.sock');
        $server = proc_open(['php', 'bin/console', 'app:event-store-server', '--no-debug'], [1 => ['file', Kit\notes() . '.server', 'w'], 2 => ['redirect', 1]], $pipes, Kit\kernel()->getProjectDir());
        until(static fn (): bool => file_exists(getenv('EVENTSTORE_SERVER')));
        $holder = Kit\pdo(getenv('DATABASE_URL'));
        $holder->exec('BEGIN; SELECT pg_advisory_xact_lock(4711);');
        $add = static fn (): array => post('/tasks/add-task', ['title' => 'T']);
        $from = microtime(true);
        $got = together(array_map(static fn (int $n): Closure => static function () use ($n, $add): array {
            usleep($n === 0 ? 0 : 1_000_000);
            $answer = $add();
            return [$answer['status'], $answer['body']['details']['errorCode'] ?? $answer['body']];
        }, range(0, 8)), static fn () => get('/health'), static function () use (&$from): void { $from = microtime(true); });
        $seconds = microtime(true) - $from;
        $holder->exec('ROLLBACK');
        $next = $add()['status'];
        proc_terminate($server);
        proc_close($server);
        return [$got, $seconds, $next, count(events())];
        PHP, example: 'todo');
        self::assertSame(array_fill(0, 9, [503, 'STORE_UNAVAILABLE']), $got[0]);
        self::assertLessThan(35, $got[1]);
        self::assertContains($got[2], [200, 201]);
    }

    // blueprint-test: R11-21.feed-page-ends-at-its-size
    public function testAFeedPageEndsAtItsSize(): void
    {
        $got = self::inApp(App::POSTGRES, <<<'PHP'
        ini_set('memory_limit', '-1');
        prepare();
        foreach ([9, 5, 5, 5, 0] as $n => $mib) {
            append('/row/' . $n, data: ['text' => str_repeat('x', $mib * 1_048_576)]);
        }
        $stream = new App\Shared\EventStore\EventStream(store());
        $stream->observe('/', -1);
        $pages = [];
        while (count(array_merge(...$pages)) < 5) {
            $pages[] = array_column($stream->take(100, 5000), 'id');
        }
        return $pages;
        PHP);
        self::assertSame([['1'], ['2', '3'], ['4', '5']], $got);
    }
}
