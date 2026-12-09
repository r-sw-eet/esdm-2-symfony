<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The one failure rule of every subscription, with the runner of an app on real stores (1002 sections 1 to 12). */
final class SubscriptionTest extends LiveTestCase
{
    // blueprint-test: P1002-1.transient-is-retried-for-ever
    #[DataProvider('targets')]
    public function testTransientFailuresAreRetriedWithGrowingPauses(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            note('at ' . $e->id . ' ' . round(App\Shared\Subscription\microtime(true) * 1000));
            if ($e->id === '2' && nth('run 2') <= 10) {
                throw StoreFailure::unreachable('outage');
            }
        }, ['speed' => 50]);
        until(static fn (): bool => count(array_filter(noted(), static fn (string $l): bool => $l === 'run 2')) === 11);
        $status = until(static fn (): ?array => status()['state'] === 'running' && status()['position'] === 3 ? status() : null);
        stop($pid);
        $times = array_map(static fn (string $l): int => (int) explode(' ', $l)[2], array_values(array_filter(noted(), static fn (string $l): bool => str_starts_with($l, 'at 2 '))));
        return ['runs' => count($times), 'pauses' => array_map(static fn (int $a, int $b): int => $b - $a, array_slice($times, 0, -1), array_slice($times, 1)), 'status' => $status];
        PHP);
        self::assertSame(11, $got['runs']);
        foreach ([500, 1000, 2000, 4000, 8000, 16000, 30000, 30000, 30000, 30000] as $n => $pause) {
            self::assertGreaterThanOrEqual($pause - 1, $got['pauses'][$n]);
            self::assertLessThan($pause + 1500, $got['pauses'][$n], 'pause ' . $n);
        }
        self::assertSame(0, $got['status']['attempts']);
        self::assertSame([], $got['status']['failures'] ?? []);
    }

    // blueprint-test: P1002-2.lane-key-runs-under-the-rule
    #[DataProvider('targets')]
    public function testAKeyThatCannotBeReadHalts(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static fn (StoredEvent $e) => note('run ' . $e->id), ['speed' => 10, 'key' => static fn (StoredEvent $e): string => $e->id === '2' ? throw new RuntimeException('no key') : $e->subject]);
        $status = untilState('halted', 1);
        stop($pid);
        return [$status, noted()];
        PHP);
        self::assertSame(['2', 3, 1], [$got[0]['event_id'], $got[0]['attempts'], $got[0]['position']]);
        self::assertNotContains('run 2', $got[1]);
    }

    // blueprint-test: P1002-2.outages-between-neither-count-nor-clear
    #[DataProvider('targets')]
    public function testOutagesBetweenFailuresNeitherCountNorClear(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                throw in_array(nth('run 2'), [2, 4, 5], true) ? StoreFailure::unreachable('outage') : new RuntimeException('real');
            }
        }, ['speed' => 20]);
        $status = untilState('halted', 1);
        stop($pid);
        return [$status['attempts'], count(noted())];
        PHP);
        self::assertSame([3, 6], $got);
    }

    // blueprint-test: P1002-3.halt-wins-over-a-retry
    #[DataProvider('targets')]
    public function testAHaltWinsOverARetry(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $store = stored();
        $registry = new Registry($store, static fn () => null);
        $registry->register(SUBSCRIPTION);
        [$one, $two] = [['id' => '1', 'type' => 'test.row.a'], ['id' => '2', 'type' => 'test.row.a']];
        $registry->halt(SUBSCRIPTION, $two, 'broken', 3, static fn () => null);
        $registry->settle();
        $before = status();
        $registry->retrying(SUBSCRIPTION, $one, 'outage', 0);
        $registry->passed(SUBSCRIPTION, $one);
        $registry->settle();
        $store->write(SUBSCRIPTION, ['state' => 'retrying', 'event_id' => '1', 'attempts' => 1]);
        return [$before, status()];
        PHP);
        self::assertSame($got[0], $got[1]);
        self::assertSame(['halted', '2', 'broken', 3], [$got[1]['state'], $got[1]['event_id'], $got[1]['error'], $got[1]['attempts']]);
    }

    // blueprint-test: R11-20.too-large-event-of-a-reaction-counts
    public function testAnEventOfAReactionThatIsTooLargeHaltsItsFeedUntilTheSkip(): void
    {
        $got = self::inApp(App::ESDB, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                Kit\commands()->route('storefront.company.list-company', App\Shared\Http\Payload::of(['id' => 'c', 'name' => str_repeat('x', 100_000), 'email' => 'a@example.org']), 'c', 'rows_1:2');
            }
            note('run ' . $e->id);
        }, ['speed' => 10]);
        $halted = untilState('halted');
        Registry::skip(stored(), SUBSCRIPTION, '2');
        $after = untilState('running', 3);
        stop($pid);
        return [$halted['event_id'], $halted['attempts'], str_contains($halted['error'], 'event is too large'), $after['state'], in_array('run 3', noted(), true), events('storefront.company.listed')];
        PHP, example: '0010-external-systems');
        self::assertSame(['2', 3, true, 'running', true, []], $got);
    }

    // blueprint-test: P1002-7.unhandled-event-moves-the-cursor
    #[DataProvider('targets')]
    public function testAnUnhandledEventMovesTheCursorUnread(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        prepare();
        append('/row/1');
        append('/row/2', 'test.row.b');
        append('/row/3', 'test.row.b');
        $pid = subscribe(static fn (StoredEvent $e) => note('run ' . $e->id), ['check' => static function (array $raw): StoredEvent {
            note('read ' . $raw['id']);
            return StoredEvent::fromArray($raw);
        }]);
        $status = untilState('running', 3);
        stop($pid);
        return [$status['attempts'], noted()];
        PHP);
        self::assertSame([0, ['read 1', 'run 1']], $got);
    }

    // blueprint-test: P1002-9.keys-run-side-by-side-one-key-in-order
    #[DataProvider('targets')]
    public function testKeysRunSideBySideAndEachInOrder(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        prepare();
        for ($n = 0; $n < 20; $n++) {
            append('/row/' . ($n % 4 + 1));
        }
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '1') {
                until(static fn (): bool => count(noted()) === 15);
                note('cursor ' . json_encode(status()['position']));
            }
            note($e->subject . ' ' . $e->id);
        });
        untilState('running', 20);
        stop($pid);
        return noted();
        PHP);
        $slow = array_search('/row/1 1', $got, true);
        self::assertSame(16, $slow, 'the 15 events of the other subjects and the cursor line come first');
        self::assertContains($got[15], ['cursor null', 'cursor 0'], 'the slow event is the one at position 1');
        foreach ([1, 2, 3, 4] as $subject) {
            $mine = array_values(array_filter($got, static fn (string $l): bool => str_starts_with($l, '/row/' . $subject . ' ')));
            self::assertSame(array_map(static fn (int $n): string => '/row/' . $subject . ' ' . ($subject + 4 * $n), range(0, 4)), $mine);
        }
    }

    // blueprint-test: P1002-9.halt-stops-its-key
    #[DataProvider('targets')]
    public function testAHaltStopsItsKeyUntilTheRepair(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        prepare();
        foreach ([1, 2, 3] as $n) {
            append('/row/a');
        }
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2' && !in_array('fixed', noted(), true)) {
                note('failed 2');
                throw new RuntimeException('real');
            }
            note('run ' . $e->id);
        }, ['speed' => 10]);
        untilState('halted', 1);
        usleep(300_000);
        note('fixed');
        $repair = Registry::retry(stored(), SUBSCRIPTION);
        untilState('running', 3);
        stop($pid);
        return [$repair['ok'], noted()];
        PHP);
        self::assertSame([true, ['run 1', 'failed 2', 'failed 2', 'failed 2', 'fixed', 'run 2', 'run 3']], $got);
    }

    // blueprint-test: P1002-9.older-events-of-other-keys-finish
    #[DataProvider('targets')]
    public function testOlderEventsOfOtherKeysFinishBeforeAHalt(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        prepare();
        append('/row/a');
        append('/row/b');
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                throw new RuntimeException('real');
            }
            usleep(300_000);
            note('run 1');
        }, ['speed' => 20]);
        $status = untilState('halted', 1);
        stop($pid);
        return [$status['event_id'], noted()];
        PHP);
        self::assertSame(['2', ['run 1']], $got);
    }

    // blueprint-test: P1002-12.passed-earlier-step-keeps-the-count
    #[DataProvider('targets')]
    public function testAnEarlierStepThatPassesKeepsTheCount(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        stored()->write(SUBSCRIPTION, ['failures.2' => 1]);
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                note('run 2');
                throw new RuntimeException('real');
            }
        }, ['speed' => 10, 'key' => static function (StoredEvent $e): string {
            static $failed = false;
            if ($e->id === '2' && !$failed) {
                $failed = true;
                throw new RuntimeException('no key yet');
            }
            return $e->subject;
        }]);
        $status = untilState('halted', 1);
        stop($pid);
        return [$status['attempts'], noted()];
        PHP);
        self::assertSame([3, ['run 2']], $got);
    }

    // blueprint-test: S3-registry.status-names-the-oldest-stuck-event
    #[DataProvider('targets')]
    public function testTheStatusNamesTheOldestStuckEvent(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $registry = new Registry(stored(), static fn () => null);
        $registry->register(SUBSCRIPTION);
        [$one, $two] = [['id' => '1', 'type' => 'test.row.a'], ['id' => '2', 'type' => 'test.row.a']];
        $seen = [];
        $look = static function () use (&$seen): void { $seen[] = [status()['state'], status()['event_id']]; };
        $registry->retrying(SUBSCRIPTION, $one, 'outage', 0);
        $registry->retrying(SUBSCRIPTION, $two, 'outage', 0);
        $look();
        $registry->passed(SUBSCRIPTION, $two);
        $look();
        $registry->passed(SUBSCRIPTION, $one);
        $look();
        // 1 fails twice and is in its third attempt when 2 halts
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '1' && nth('run 1') === 3) {
                until(static fn (): bool => status()['state'] === 'halted');
                note('last of 1');
            }
            if ($e->id === '2' && nth('run 2') === 1) {
                until(static fn (): bool => count(array_keys(noted(), 'run 1', true)) === 3);
            }
            if ($e->id !== '3') {
                throw new RuntimeException('broken');
            }
        }, ['speed' => 10]);
        until(static fn (): bool => in_array('last of 1', noted(), true));
        usleep(500_000);
        $look();
        stop($pid);
        return $seen;
        PHP);
        self::assertSame([['retrying', '1'], ['retrying', '1'], ['running', null], ['halted', '2']], $got);
    }

    // blueprint-test: S3-registry.first-pass-clears-an-older-count
    #[DataProvider('targets')]
    public function testTheFirstPassClearsAnOlderCount(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        stored()->write(SUBSCRIPTION, ['failures.2' => 2]);
        $first = subscribe(static fn () => null);
        untilState('running', 3);
        $cleared = until(static fn (): ?array => isset(status()['failures']['2']) ? null : [status()['failures'] ?? []]);
        stop($first);
        database()->selectCollection(App\Shared\Subscription\MongoSubscriptions::COLLECTION)->updateOne(['_id' => SUBSCRIPTION], ['$set' => ['position' => 1]]);
        $second = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                throw new RuntimeException('real');
            }
        }, ['speed' => 0.1]);
        $status = until(static fn (): ?array => isset(status()['failures']['2']) ? status() : null);
        stop($second);
        return [$cleared, $status['state'], $status['failures']];
        PHP);
        self::assertSame([[[]], 'retrying', ['2' => 1]], [$got[0], $got[1], $got[2]]);
    }

    // blueprint-test: S3-registry.retry-clears-every-count
    #[DataProvider('targets')]
    public function testARetryClearsEveryCount(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        stored()->write(SUBSCRIPTION, ['state' => 'halted', 'event_id' => '1', 'event_type' => 'test.row.a', 'attempts' => 3, 'failures' => ['1' => 3, '2' => 2, '3' => 2]]);
        $ok = Registry::retry(stored(), SUBSCRIPTION)['ok'];
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id !== '1') {
                throw new RuntimeException('real');
            }
        }, ['speed' => 0.1]);
        $status = until(static fn (): ?array => count(status()['failures'] ?? []) === 2 ? status() : null);
        stop($pid);
        ksort($status['failures']);
        return [$ok, $status['state'], $status['failures']];
        PHP);
        self::assertSame([true, 'retrying', ['2' => 1, '3' => 1]], $got);
    }

    // blueprint-test: S3-registry.retrying-left-by-a-stopped-worker-ends
    #[DataProvider('targets')]
    public function testARetryingThatAStoppedWorkerLeftEnds(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        stored()->write(SUBSCRIPTION, ['state' => 'retrying', 'event_id' => '3', 'event_type' => 'test.row.a', 'error' => 'outage', 'position' => 3]);
        $pid = subscribe(static fn () => note('run'));
        $status = untilState('running', 3);
        stop($pid);
        return [$status['error'], noted()];
        PHP);
        self::assertSame([null, []], $got);
    }

    // blueprint-test: R5-3.subscription-count-survives-a-status-outage
    #[DataProvider('targets')]
    public function testACountSurvivesAnOutageOfTheReadStore(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        failMongo(['update'], 4, ['closeConnection' => true, 'appName' => 'worker', 'namespace' => getenv('MONGO_DB') . '.subscriptions']);
        $pid = subscribe(static function (StoredEvent $e): void {
            note('run ' . $e->id . ' stored ' . (status()['failures']['1'] ?? 0));
            throw new RuntimeException('real');
        }, ['speed' => 10, 'key' => static fn (): string => 'one']);
        $status = untilState('halted');
        stop($pid);
        return [$status['attempts'], noted()];
        PHP);
        self::assertSame([3, ['run 1 stored 0', 'run 1 stored 1', 'run 1 stored 2']], $got);
    }

    // blueprint-test: R6-4.any-throw-halts-at-three
    #[DataProvider('targets')]
    public function testAnyThrowHaltsAtThree(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                note('run 2');
                throw new Error('not an exception');
            }
        }, ['speed' => 10]);
        $status = untilState('halted', 1);
        stop($pid);
        return [$status['event_id'], $status['attempts'], noted()];
        PHP);
        self::assertSame(['2', 3, ['run 2', 'run 2', 'run 2']], $got);
    }

    // blueprint-test: R8-15.event-without-an-answer-shows-as-retrying
    #[DataProvider('targets')]
    public function testAnEventWithoutAnAnswerShowsAsRetrying(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            note('run ' . $e->id);
            if ($e->id === '2') {
                note('began ' . round(microtime(true) * 1000));
                until(static fn (): bool => in_array('go on', noted(), true), 60_000);
            }
        });
        until(static fn (): bool => count(noted()) === 4);
        usleep(300_000);
        $before = status()['state'];
        advance(31_000);
        $still = untilState('retrying');
        $early = Registry::degraded(Registry::statuses(stored(), [SUBSCRIPTION]), (microtime(true) + 200) * 1000);
        $late = Registry::degraded(Registry::statuses(stored(), [SUBSCRIPTION]), (microtime(true) + 301) * 1000);
        note('go on');
        $after = untilState('running', 3);
        stop($pid);
        return ['before' => $before, 'still' => $still, 'early' => $early, 'late' => array_column($late, 'id'), 'noted' => noted(), 'since' => (float) (new DateTimeImmutable($still['since']))->format('U.v') * 1000];
        PHP);
        self::assertSame('running', $got['before']);
        self::assertSame(['2', 'no progress for 30 s', 0], [$got['still']['event_id'], $got['still']['error'], $got['still']['attempts']]);
        self::assertArrayNotHasKey('failures', $got['still']);
        $began = (float) substr(array_values(preg_grep('/^began/', $got['noted']) ?: [])[0], 6);
        self::assertEqualsWithDelta($began, $got['since'], 2000);
        self::assertSame([[], ['it_rows_1']], [$got['early'], $got['late']]);
        $runs = array_values(preg_grep('/^run/', $got['noted']) ?: []);
        sort($runs);
        self::assertSame(['run 1', 'run 2', 'run 3'], $runs);
    }

    // blueprint-test: S3-registry.halt-and-skip-log-critical
    #[DataProvider('targets')]
    public function testAHaltIsLoggedCritical(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                throw new RuntimeException('real');
            }
        }, ['speed' => 10]);
        untilState('halted', 1);
        stop($pid);
        return array_values(preg_grep('/^CRITICAL/', logged()));
        PHP);
        self::assertCount(1, $got);
        self::assertStringContainsString('it_rows_1', $got[0]);
        self::assertStringContainsString('event 2', $got[0]);
        self::withApp($target, static function (App $app): void {
            $id = $app->ask(self::KIT . <<<'PHP'
            prepare();
            $id = Kit\declared()[0];
            stored()->ensure([$id => 'beginning'], static fn () => null);
            stored()->write($id, ['state' => 'halted', 'event_id' => '7', 'event_type' => 't', 'error' => 'x', 'attempts' => 3]);
            return $id;
            PHP);
            [$code, $output] = $app->run(['php', 'bin/console', 'app:ops', '--no-debug', 'skip', $id, '7']);
            $critical = array_values(preg_grep('/CRITICAL/', explode("\n", $output)) ?: []);
            self::assertSame([0, 1], [$code, count($critical)], $output);
            self::assertStringContainsString($id, $critical[0]);
            self::assertStringContainsString('7', $critical[0]);
        });
    }

    // blueprint-test: S3-registry.one-outage-writes-one-status
    #[DataProvider('targets')]
    public function testOneOutageWritesOneStatusEach(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $admin = (new MongoDB\Client(getenv('MONGO_URL')));
        $admin->selectDatabase(getenv('MONGO_DB'))->command(['profile' => 2]);
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id !== '1' && nth('run ' . $e->id) <= 10) {
                throw StoreFailure::unreachable('outage');
            }
        }, ['speed' => 100, 'key' => static fn (): string => 'one']);
        until(static fn (): bool => status()['state'] === 'running' && status()['position'] === 3);
        stop($pid);
        $states = [];
        foreach (database()->selectCollection('system.profile')->find(['op' => 'update', 'ns' => getenv('MONGO_DB') . '.subscriptions', 'appName' => 'worker'], ['sort' => ['ts' => 1]]) as $write) {
            $state = $write['command']['u']['$set']['state'] ?? null;
            if ($state !== null) {
                $states[] = $state;
            }
        }
        return $states;
        PHP);
        self::assertSame(['retrying', 'running', 'retrying', 'running'], $got);
    }

    // blueprint-test: R6-4.own-stop-ends-the-lane
    #[DataProvider('targets')]
    public function testTheOwnStopEndsTheLane(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $handle = static function (StoredEvent $e): void {
            note('run ' . $e->id);
            if ($e->id === '2' && !in_array('stopped', noted(), true)) {
                pcntl_signal(SIGTERM, static fn () => null);
                while (true) {
                    usleep(100_000);
                }
            }
            note('done ' . $e->id);
        };
        $pid = subscribe($handle, ['key' => static fn (): string => 'one']);
        until(static fn (): bool => in_array('run 2', noted(), true));
        $began = microtime(true);
        stop($pid);
        $took = microtime(true) - $began;
        note('stopped');
        $between = status();
        $pid = subscribe($handle, ['key' => static fn (): string => 'one']);
        untilState('running', 3);
        stop($pid);
        return [$took, $between['state'], $between['failures'] ?? [], $between['position'], noted()];
        PHP);
        // what runs may finish for 8 s
        self::assertGreaterThan(7.9, $got[0]);
        self::assertLessThan(10, $got[0]);
        self::assertSame(['running', [], 1, ['run 1', 'done 1', 'run 2', 'stopped', 'run 2', 'done 2', 'run 3', 'done 3']], array_slice($got, 1));
    }

    // blueprint-test: P1002-9.repair-while-another-lane-writes
    #[DataProvider('targets')]
    public function testARepairWhileAnotherLaneWrites(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        prepare();
        append('/row/a');
        append('/row/b');
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '1') {
                until(static fn (): bool => in_array('repaired', noted(), true));
                usleep(200_000);
            }
            if ($e->id === '2' && !in_array('repaired', noted(), true)) {
                throw new RuntimeException('real');
            }
            note('done ' . $e->id);
        }, ['speed' => 5]);
        untilState('halted');
        $ok = Registry::retry(stored(), SUBSCRIPTION)['ok'];
        note('repaired');
        append('/row/c');
        untilState('running', 3);
        stop($pid);
        $done = array_values(preg_grep('/^done/', noted()));
        sort($done);
        return [$ok, $done];
        PHP);
        self::assertSame([true, ['done 1', 'done 2', 'done 3']], $got);
    }

    // blueprint-test: S1-failure.kinds-and-states-are-the-family-names
    #[DataProvider('targets')]
    public function testTheKindsAndStatesHaveTheNamesOfTheFamily(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        return [array_column(FailureKind::cases(), 'value'), array_column(App\Shared\Subscription\SubscriptionState::cases(), 'value')];
        PHP);
        foreach (['transient', 'refusal', 'fatal'] as $kind) {
            self::assertContains($kind, $got[0]);
        }
        self::assertEqualsCanonicalizing(['running', 'retrying', 'halted'], $got[1]);
    }

    // blueprint-test: R8-15.standstill-ends-in-the-real-failure
    #[DataProvider('targets')]
    public function testAStandstillEndsInTheRealFailure(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        $got = [];
        foreach (['fatal', 'transient'] as $kind) {
            if ($kind === 'fatal') {
                feed3();
            } else {
                database()->selectCollection('subscriptions')->deleteMany([]);
                stored()->ensure([SUBSCRIPTION => 'beginning'], static fn () => null);
            }
            @unlink(Kit\notes() . '.ahead');
            $pid = subscribe(static function (StoredEvent $e) use ($kind): void {
                if ($e->id === '2') {
                    note('run ' . $kind);
                    usleep(700_000);
                    throw $kind === 'fatal' ? new RuntimeException('the real one') : StoreFailure::unreachable('the outage');
                }
            }, ['speed' => 50]);
            $got[$kind] = $kind === 'fatal' ? untilState('halted', 1) : until(static fn (): ?array => status()['state'] === 'retrying' && !str_contains(status()['error'], 'no progress') ? status() : null);
            $got[$kind]['log'] = count(preg_grep('/no progress/', logged()));
            stop($pid);
        }
        return [$got, count(array_keys(noted(), 'run fatal', true))];
        PHP);
        self::assertSame([3, 'halted', 3], [$got[1], $got[0]['fatal']['state'], $got[0]['fatal']['attempts']]);
        self::assertStringContainsString('the real one', $got[0]['fatal']['error']);
        self::assertGreaterThan(0, $got[0]['fatal']['log'], 'the standstill was shown before');
        self::assertSame(['retrying', 0], [$got[0]['transient']['state'], $got[0]['transient']['attempts']]);
        self::assertStringContainsString('the outage', $got[0]['transient']['error']);
    }

    // blueprint-test: R7-8.halt-text-names-the-root-cause
    #[DataProvider('targets')]
    public function testTheHaltNamesTheRootCause(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static fn () => throw new RuntimeException('event store refused', 0, new RuntimeException('schema conflict: amount is missing')), ['speed' => 10]);
        $status = untilState('halted');
        stop($pid);
        $id = Kit\declared()[0];
        stored()->ensure([$id => 'beginning'], static fn () => null);
        stored()->write($id, array_intersect_key($status, ['state' => 1, 'event_id' => 1, 'event_type' => 1, 'error' => 1, 'attempts' => 1, 'since' => 1]));
        return [$status['error'], json_encode(Kit\get('/health')['body']['haltedSubscriptions'])];
        PHP);
        foreach ($got as $text) {
            self::assertStringContainsString('event store refused', $text);
            self::assertStringContainsString('schema conflict: amount is missing', $text);
        }
    }
}
