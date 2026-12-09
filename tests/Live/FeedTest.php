<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** Feeds and their cursors on the real event stores. */
final class FeedTest extends LiveTestCase
{
    private const HELPERS = <<<'PHP'
    use App\Shared\EventStore\DomainEvent;
    use App\Shared\EventStore\EventStore;
    use App\Shared\Subscription\Runner;
    use App\Shared\Subscription\Subscription;
    $untilCursor = static fn (int $position, string $id = SUBSCRIPTION, int $ms = 20_000) => until(static fn (): bool => stored()->load($id) === $position, $ms);
    /** One event each on subjects of their own, in few appends. */
    $fill = static function (string $type, int $count): void {
        for ($n = 0; $n < $count; $n++) {
            $calls[] = ['/row/' . md5($type . $n), [new DomainEvent($type, ['n' => $n])], 'c'];
        }
        foreach ($calls as $call) {
            store()->append(...$call);
        }
    };
    $quiet = static function (string $line): int {
        for ($seen = -1; $seen !== ($now = count(array_keys(noted(), $line, true)));) {
            $seen = $now;
            usleep(700_000);
        }
        return $seen;
    };

    PHP;

    // blueprint-test: R3-3.fresh-cursor-has-no-position
    #[DataProvider('targets')]
    public function testAFreshCursorHasNoPositionAndTheFirstEventIsHandled(string $target): void
    {
        $first = $target === App::ESDB ? 0 : 1;
        self::assertSame([[null, null, null], ['event ' . $first], $first], self::inApp($target, self::HELPERS . <<<'PHP'
        store()->setup();
        stored()->ensure([SUBSCRIPTION => 'beginning'], static fn (): ?int => null);
        $fresh = [status()['position'] ?? null, stored()->load(SUBSCRIPTION)];
        $pid = subscribe(static fn (StoredEvent $e) => note('event ' . $e->id));
        usleep(500_000);
        $fresh[] = status()['position'] ?? null;
        append('/row/1');
        settled(SUBSCRIPTION);
        usleep(300_000);
        $seen = [$fresh, noted(), stored()->load(SUBSCRIPTION)];
        stop($pid);
        return $seen;
        PHP));
    }

    // blueprint-test: S3-cursor.renamed-subscription-keeps-its-cursor
    #[DataProvider('targets')]
    public function testARenamedSubscriptionGoesOnAtTheCursorOfItsOldId(string $target): void
    {
        self::assertSame([7, ['event 8', 'event 9'], 9], self::inApp($target, self::HELPERS . <<<'PHP'
        boot();
        while (store()->head() < 9) {
            append('/row/1');
        }
        if (Kit\onPostgres()) {
            change("CREATE TABLE subscriptions (id text PRIMARY KEY, position bigint NOT NULL); INSERT INTO subscriptions VALUES ('block_on_fee', 7)");
        } else {
            database()->selectCollection('subscription_cursors')->insertOne(['_id' => 'block_on_fee', 'position' => 7]);
        }
        started();
        $seen = [stored()->load('policy_block_on_fee_1')];
        $pid = subscribe(static fn (StoredEvent $e) => note('event ' . $e->id), ['id' => 'policy_block_on_fee_1']);
        $untilCursor(9, 'policy_block_on_fee_1');
        stop($pid);
        started();
        return [...$seen, noted(), stored()->load('policy_block_on_fee_1')];
        PHP));
    }

    // blueprint-test: S3-cursor.renamed-subscription-keeps-its-cursor
    #[DataProvider('targets')]
    public function testWithoutAnOldCursorARenamedSubscriptionStartsAsDeclared(string $target): void
    {
        self::assertSame([null, 9], self::inApp($target, <<<'PHP'
        boot();
        while (store()->head() < 9) {
            append('/row/1');
        }
        started();
        return [stored()->load('titles_1'), stored()->load('policy_block_on_fee_1')];
        PHP));
    }

    // blueprint-test: S3-cursor.saved-while-running-and-again-after-a-failure
    #[DataProvider('targets')]
    public function testTheCursorIsSavedWhileTheFeedRunsAndAgainAfterALostSave(string $target): void
    {
        self::assertSame([3, 6, true, 'running'], self::inApp($target, self::HELPERS . <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                until(static fn (): bool => stored()->load(SUBSCRIPTION) === 1);
                failMongo(['update'], 1, ['closeConnection' => true, 'appName' => 'worker']);
            }
        });
        $untilCursor(3, ms: 5000);
        $seen = [stored()->load(SUBSCRIPTION)];
        foreach ([4, 5, 6] as $n) {
            append('/row/' . $n);
        }
        $untilCursor(6, ms: 5000);
        $seen = [...$seen, stored()->load(SUBSCRIPTION), preg_grep('/cursors not saved yet/', logged()) !== [], status()['state']];
        stop($pid);
        return $seen;
        PHP));
    }

    // blueprint-test: S3-cursor.save-never-moves-back
    #[DataProvider('targets')]
    public function testALateSaveDoesNotMoveTheCursorBack(string $target): void
    {
        self::assertSame(9, self::inApp($target, <<<'PHP'
        stored()->ensure([SUBSCRIPTION => 'beginning'], static fn (): ?int => null);
        stored()->save([SUBSCRIPTION => ['position' => 9]]);
        stored()->save([SUBSCRIPTION => ['position' => 7]]);
        return stored()->load(SUBSCRIPTION);
        PHP));
    }

    // blueprint-test: S4.cursor-is-saved-in-bursts
    #[DataProvider('targets')]
    public function test200EventsTakeFewCursorWrites(string $target): void
    {
        [$handled, $writes, $atHead] = self::inApp($target, self::HELPERS . <<<'PHP'
        prepare();
        $fill('test.row.a', 200);
        database()->command(['profile' => 2]);
        $pid = subscribe(static fn () => note('run'));
        $untilCursor(store()->head());
        usleep(300_000);
        $atHead = stored()->load(SUBSCRIPTION) === store()->head();
        stop($pid);
        $writes = database()->selectCollection('system.profile')->countDocuments(['op' => 'update', 'ns' => getenv('MONGO_DB') . '.subscriptions', 'appName' => 'worker', 'command.u.$set.position' => ['$exists' => true]]);
        return [count(noted()), $writes, $atHead];
        PHP);
        self::assertSame([200, true], [$handled, $atHead]);
        self::assertGreaterThan(0, $writes);
        self::assertLessThan(50, $writes);
    }

    // blueprint-test: S4.in-flight-and-window-are-bounded
    #[DataProvider('targets')]
    public function test16EventsAreHandledAtOnceAnd1024WaitBehindAnOpenOne(string $target): void
    {
        self::assertSame([16, 40, 1024, 1200], self::inApp($target, self::HELPERS . <<<'PHP'
        prepare();
        $fill('test.row.a', 40);
        $pid = subscribe(static function (): void {
            note('started');
            until(static fn (): bool => is_file(Kit\notes() . '.open'), 60_000);
            note('done');
        });
        $seen = [$quiet('started')];
        touch(Kit\notes() . '.open');
        until(static fn (): bool => count(array_keys(noted(), 'done', true)) === 40);
        $seen[] = $quiet('started');
        stop($pid);

        stored()->ensure(['wide_1' => 'beginning'], static fn (): ?int => null);
        $fill('test.row.b', 1201);
        $first = store()->head() - 1200;
        $pid = subscribe(static function (StoredEvent $e) use ($first): void {
            if ((int) $e->id === $first) {
                until(static fn (): bool => is_file(Kit\notes() . '.release'), 100_000);
                return;
            }
            note('behind');
        }, ['id' => 'wide_1', 'types' => ['test.row.b']]);
        until(static fn (): bool => count(noted()) >= 80 + 1000, 60_000);
        $seen[] = $quiet('behind');
        touch(Kit\notes() . '.release');
        $untilCursor(store()->head(), 'wide_1', 60_000);
        $seen[] = $quiet('behind');
        stop($pid);
        return $seen;
        PHP));
    }

    // blueprint-test: P1001-2.postgres-feed-waits-for-open-transactions
    public function testAFeedNeverPassesAPositionWhoseTransactionIsStillOpen(): void
    {
        self::assertSame([96, 96, true, true], self::inApp(App::POSTGRES, self::HELPERS . <<<'PHP'
        prepare();
        $pid = subscribe(static fn (StoredEvent $e) => note($e->id), ['key' => static fn (): string => 'one']);
        $calls = [static function (): void {
            $items = json_encode([store()->item('/row/slow', [['test.row.a', '{"n":1}']], 'c')]);
            for ($i = 0; $i < 6; $i++) {
                Kit\besideStore()->beginTransaction();
                Kit\besideStore()->prepare('SELECT ' . EventStore::APPEND . '(?::jsonb, ?::bigint)')->execute([$items, EventStore::APPEND_LOCK]);
                if ($i === 1) {
                    sleep(1);
                }
                Kit\besideStore()->commit();
            }
        }];
        for ($w = 1; $w < 16; $w++) {
            $calls[$w] = static function () use ($w): void {
                for ($i = 0; $i < 6; $i++) {
                    append('/row/' . $w);
                }
            };
        }
        together($calls);
        settled(SUBSCRIPTION);
        usleep(300_000);
        $handled = array_map(intval(...), noted());
        $sorted = $handled;
        sort($sorted);
        $seen = [count($handled), count(array_unique($handled)), $sorted === $handled, stored()->load(SUBSCRIPTION) === store()->head()];
        stop($pid);
        return $seen;
        PHP));
    }

    // blueprint-test: S4.feeds-share-three-connections
    public function testElevenSubscriptionsShareTheConnectionsOfOneWorker(): void
    {
        [$handled, , $idle, $most] = self::inApp(App::POSTGRES, self::HELPERS . <<<'PHP'
        prepare();
        $ids = array_map(static fn (int $i): string => 'feed_' . $i . '_1', range(0, 10));
        stored()->ensure(array_fill_keys($ids, 'beginning'), static fn (): ?int => null);
        $subscriptions = array_map(static fn (string $id, int $i): Subscription => new Subscription(
            $id, '/', ['test.row.f' . $i], StoredEvent::fromArray(...), static fn (StoredEvent $e): string => $e->subject,
            static fn () => note(sprintf('%.6F', microtime(true))),
        ), $ids, array_keys($ids));
        $pid = Kit\background(static fn ($stored, $log): array => [$runner = new Runner($subscriptions, $stored, $log), $runner->work(...)]);
        $held = static fn (): int => (int) sql('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid()')[0]['n'];
        sleep(3);
        $idle = $held();
        foreach (array_keys($ids) as $i) {
            append('/row/' . $i, 'test.row.f' . $i);
        }
        store()->close();
        $from = microtime(true);
        $most = 0;
        until(static function () use ($held, &$most): bool {
            $most = max($most, $held());
            return count(noted()) === 11;
        }, 60_000);
        $seen = [count(noted()), max(array_map(floatval(...), noted())) - $from, $idle, $most];
        stop($pid);
        return $seen;
        PHP);
        self::assertSame(11, $handled);
        self::assertLessThanOrEqual(3 + 10 + 1, max($idle, $most));
    }

    // blueprint-test: S5.append-wakes-an-idle-feed
    public function testAnAppendWakesAnIdleFeed(): void
    {
        $path = 'src/Shared/EventStore/EventStream.php';
        // the poll stands still, so only a notification wakes the feed
        $still = str_replace('POLL_INTERVAL_MS = 2_000', 'POLL_INTERVAL_MS = 600_000', App::files('library', App::POSTGRES)[$path], $count);
        self::assertSame([1, 5], [$count, self::inApp(App::POSTGRES, self::HELPERS . <<<'PHP'
        prepare();
        $pid = subscribe(static fn () => note('run'));
        until(static fn (): bool => sql("SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND query ILIKE 'LISTEN%' AND state = 'idle'") !== []);
        usleep(500_000);
        for ($i = 0; $i < 5; $i++) {
            append('/row/' . $i);
            until(static fn (): bool => count(noted()) === $i + 1, 30_000);
        }
        stop($pid);
        return count(noted());
        PHP, files: [$path => $still])]);
    }

    private const ROLE = <<<'PHP'
    $role = 'bare_' . bin2hex(random_bytes(4));
    $admin = getenv('DATABASE_URL');
    $at = parse_url($admin);
    $bare = sprintf('postgresql://%s:pw@%s:%d%s', $role, $at['host'], $at['port'], $at['path']);
    boot();
    change("CREATE ROLE $role LOGIN PASSWORD 'pw'");
    register_shutdown_function(static fn () => change("DROP OWNED BY $role; DROP ROLE $role"));

    PHP;

    // blueprint-test: R4-1.insufficient-privilege-is-misconfigured
    public function testARefusedPrivilegeIsAConfigurationError(): void
    {
        $got = self::inApp(App::POSTGRES, self::HELPERS . self::ROLE . <<<'PHP'
        env('DATABASE_URL', $bare);
        $read = judge(static fn () => iterator_to_array(store()->load('/row/1')));
        $write = judge(static fn () => append('/row/1'));
        store()->close();
        return array_map(static fn (array $j): array => [$j[0], App\Shared\Subscription\Failure::describe($j[2])], [$read, $write]);
        PHP);
        self::assertSame(['misconfigured', 'misconfigured'], array_column($got, 0), json_encode($got));
        foreach ($got as [, $text]) {
            self::assertStringContainsString('42501', $text);
        }
    }

    // blueprint-test: R4-1.lost-privilege-halts-the-feed-at-three
    public function testAFeedWhosePrivilegeIsTakenHaltsAtTheThirdReadByName(): void
    {
        [$before, $halted, $repaired, $after, $handled] = self::inApp(App::POSTGRES, self::HELPERS . self::ROLE . <<<'PHP'
        prepare();
        change("GRANT SELECT ON eventstore TO $role");
        foreach ([1, 2, 3] as $n) {
            append('/row/' . $n);
        }
        env('DATABASE_URL', $bare);
        $pid = subscribe(static fn (StoredEvent $e) => note($e->id), ['speed' => 20, 'key' => static fn (): string => 'one']);
        env('DATABASE_URL', $admin);
        $untilCursor(3);
        $before = [status()['state'], (int) sql("SELECT count(*) AS n FROM pg_stat_activity WHERE usename = '$role'")[0]['n'] > 0];
        change("REVOKE SELECT ON eventstore FROM $role");
        append('/other/1', 'test.it.filler');
        $halted = untilState('halted');
        change("GRANT SELECT ON eventstore TO $role");
        append('/row/4');
        $repaired = Registry::retry(stored(), SUBSCRIPTION)['ok'];
        $untilCursor(store()->head());
        $after = status()['state'];
        $handled = noted();
        posix_kill(-$pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        return [$before, $halted, $repaired, $after, $handled];
        PHP);
        self::assertSame(['running', true], $before);
        self::assertSame([3, 3, 'read-after'], [$halted['position'], $halted['attempts'], $halted['event_type']]);
        self::assertSame('3', $halted['event_id']);
        self::assertStringContainsString('permission denied for table eventstore', $halted['error']);
        self::assertSame([true, 'running', ['1', '2', '3', '5']], [$repaired, $after, $handled]);
    }

    // blueprint-test: P1002-10.broken-stream-hands-over-what-came-before
    public function testWhatCameBeforeABreakOfTheStreamIsHandled(): void
    {
        $run = static fn (string $end): array => self::inApp(App::ESDB, self::HELPERS . <<<'PHP'
        $stored = array_map(static fn (int $n): array => ['type' => 'event', 'data' => ['specversion' => '1.0', 'id' => (string) $n, 'source' => 'https://it', 'subject' => '/row/' . $n, 'type' => 'test.row.a', 'time' => '2026-01-01T00:00:00.000000000Z', 'datacontenttype' => 'application/json', 'data' => ['payload' => ['n' => $n]], 'hash' => '0', 'predecessorhash' => '0']], [1, 2]);
        env('ESDB_URL', standIn(static function (Wire $wire, array $asked) use ($stored, $input): void {
            if ($asked['path'] !== '/api/v2/data/observe-events') {
                answerRead($wire, $asked, $stored);
                return;
            }
            if (nth('feed') > 1) {
                $input === '401' ? $wire->send(401, 'unauthorized') : $wire->reset();
                return;
            }
            $wire->open();
            foreach ($stored as $event) {
                $wire->line($event);
            }
            // a body that just ends comes in one burst with its events; a reset may overtake them
            if ($input !== 'end') {
                usleep(100_000);
                $wire->reset();
            }
        }));
        stored()->ensure([SUBSCRIPTION => 'beginning'], static fn (): ?int => null);
        $pid = subscribe(static fn (StoredEvent $e) => note('event ' . $e->id), ['speed' => 20]);
        untilState($input === '401' ? 'halted' : 'retrying', 2);
        until(static fn (): bool => count(array_keys(noted(), 'feed', true)) > 1);
        $status = status();
        stop($pid);
        $handled = array_values(array_diff(noted(), ['feed']));
        sort($handled);
        return [$handled, $status['position'], $status['state'], $status['attempts']];
        PHP, $end);
        self::assertSame([
            [['event 1', 'event 2'], 2, 'retrying', 0],
            [['event 1', 'event 2'], 2, 'retrying', 0],
            [['event 1', 'event 2'], 2, 'halted', 3],
        ], [$run('reset'), $run('end'), $run('401')]);
    }

    /** A subscription that reads again while a page for another subject is under way keeps its own place. */
    #[DataProvider('targets')]
    public function testAPageOfAnotherSubjectMovesNoOtherSubscription(string $target): void
    {
        $got = self::inApp($target, self::HELPERS . <<<'PHP'
        $subscription = static fn (string $id, string $subject): Subscription => new Subscription($id, $subject, ['test.row.a'], StoredEvent::fromArray(...), static fn (StoredEvent $e): string => $e->subject, static fn () => null);
        $runner = new Runner([$subscription('left_1', '/left'), $subscription('right_1', '/right'), $subscription('all_1', '/')], stored(), static fn () => null);
        $all = (new ReflectionProperty(Runner::class, 'subscriptions'))->getValue($runner);
        $begin = (new ReflectionMethod(Runner::class, 'begin'))->getClosure($runner);
        stored()->ensure(array_fill_keys(array_keys($all), 'beginning'), static fn (): ?int => null);
        foreach ($all as $id => $progress) {
            stored()->write($id, ['position' => 10]);
            $begin($progress);
        }
        $take = (new ReflectionMethod(Runner::class, 'readOrHalt'))->getClosure($runner);
        $page = static fn (string $subject, int $after, int $last): array => ['after' => $after, 'subject' => $subject, 'last' => $last, 'events' => [['id' => (string) $last, 'type' => 'test.row.a', 'subject' => '/left/1']]];
        $read = static fn (): array => array_map(static fn (object $p): array => [$p->read, count($p->pending)], array_values($all));
        $take($page('/left', 10, 20));
        $one = $read();
        $take($page('/', 10, 20));
        return [$one, $read()];
        PHP);
        self::assertSame([[[20, 1], [10, 0], [10, 0]], [[20, 1], [20, 1], [20, 1]]], $got);
    }

    private const TWO = <<<'PHP'
    /** Two subscriptions in one runner, as the worker runs them; each notes its name and the `n` of the event. */
    $two = static fn (array $subjects, array $types, Closure $handle): int => Kit\background(static function ($stored, $log) use ($subjects, $types, $handle): array {
        $of = static fn (string $name): Subscription => new Subscription($name . '_1', $subjects[$name], $types[$name], StoredEvent::fromArray(...), static fn (): string => 'one', static fn (StoredEvent $e) => $handle($name, (int) $e->payload['n']));
        $runner = new Runner(array_map($of, array_keys($subjects)), $stored, $log);
        return [$runner, $runner->work(...)];
    });
    $handled = static fn (string $name): array => array_values(array_map(static fn (string $l): int => (int) explode(' ', $l)[1], preg_grep('/^' . $name . ' \d/', noted())));
    $cursors = static function (string ...$ids) use ($untilCursor): array {
        array_map(static fn (string $id) => $untilCursor(store()->head(), $id, 30_000), $ids);
        return array_map(static fn (string $id): bool => stored()->load($id) === store()->head(), $ids);
    };

    PHP;

    // blueprint-test: R12-4.subscription-far-behind-loses-nothing
    #[DataProvider('targets')]
    public function testASubscriptionFarBehindLosesNothing(string $target): void
    {
        $got = self::inApp($target, self::HELPERS . self::TWO . <<<'PHP'
        prepare();
        $events = static fn (int $from, int $to): array => array_map(static fn (int $n): DomainEvent => new DomainEvent('test.row.a', ['n' => $n]), range($from, $to));
        store()->append('/row/1', $events(1, 350), 'c');
        stored()->ensure(['ahead_1' => 'end', 'behind_1' => 'beginning'], static fn (): int => store()->head());
        // it stands still until the other one follows the open stream
        stored()->write('behind_1', ['position' => 0, 'state' => 'halted', 'event_id' => '1', 'event_type' => 'test.row.a', 'error' => 'it', 'attempts' => 3]);
        $pid = $two(['ahead' => '/', 'behind' => '/'], ['ahead' => ['test.row.a'], 'behind' => ['test.row.a']], static function (string $name, int $n): void {
            usleep(3_000);
            note($name . ' ' . $n);
        });
        sleep(2);
        $released = Registry::retry(stored(), 'behind_1')['ok'];
        until(static fn (): bool => $handled('behind') !== []);
        $caughtUp = in_array(350, $handled('behind'), true);
        store()->append('/row/2', $events(351, 400), 'c');
        $ends = $cursors('ahead_1', 'behind_1');
        stop($pid);
        return [$released, $caughtUp, $handled('behind'), $handled('ahead'), $ends];
        PHP);
        self::assertSame([true, false, range(1, 400), range(351, 400), [true, true]], $got);
    }

    // blueprint-test: R12-4.restarted-subscription-takes-no-page-of-another
    #[DataProvider('targets')]
    public function testARestartedSubscriptionTakesNoPageOfAnother(string $target): void
    {
        $got = self::inApp($target, self::HELPERS . self::TWO . <<<'PHP'
        prepare();
        $turns = static function (int $from, int $to): void {
            for ($n = $from; $n <= $to; $n++) {
                append('/left/1', 'test.row.a', ['n' => $n]);
                append('/right/1', 'test.row.b', ['n' => $n]);
            }
        };
        $turns(1, 30);
        stored()->ensure(['left_1' => 'beginning', 'right_1' => 'beginning'], static fn (): ?int => null);
        $name = Kit\onPostgres() ? 'DATABASE_URL' : 'ESDB_URL';
        $direct = getenv($name);
        $proxy = new Proxy($direct);
        env($name, $proxy->url);
        $pid = $two(['left' => '/left', 'right' => '/right'], ['left' => ['test.row.a'], 'right' => ['test.row.b']], static function (string $name, int $n): void {
            if ($name === 'left' && $n === 10 && !in_array('repaired', noted(), true)) {
                throw new RuntimeException('broken');
            }
            note($name . ' ' . $n);
        });
        env($name, $direct);
        until(static fn (): bool => status('left_1')['state'] === 'halted');
        $untilCursor(store()->head(), 'right_1');
        // the other one asks again from its place, and the answer stays away
        $proxy->cutAndFreezeAt('right');
        until(static fn (): bool => $proxy->hits() > 0);
        $turns(31, 50);
        note('repaired');
        $released = Registry::retry(stored(), 'left_1')['ok'];
        until(static fn (): bool => preg_grep('/left_1 released/', logged()) !== []);
        usleep(200_000);
        $proxy->thaw();
        $ends = $cursors('left_1', 'right_1');
        stop($pid);
        return [$released, $handled('left'), $handled('right'), $ends];
        PHP);
        self::assertSame([true, range(1, 50), range(1, 50), [true, true]], $got);
    }
}
