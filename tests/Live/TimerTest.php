<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** When a timer fires, the id of its arming, and which events belong to an instance. */
final class TimerTest extends ProcessTestCase
{
    private const LOANS = <<<'PHP'
    $open = static fn (string $id) => append('/loan/' . $id, OPENED[0], ['id' => $id, 'copyId' => 'copy-' . $id, 'remindAt' => '2020-01-01T00:00:00.000Z'] + OPENED[1]);
    $tell = static fn (string $command, array $data, string $id) => note($command . ' ' . $data['id']);

    PHP;

    // blueprint-test: R11-1.stored-event-comes-before-a-due-timer
    #[DataProvider('targets')]
    public function testAStoredEventIsAppliedBeforeADueTimerFires(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        store()->setup();
        $open('l1');
        $open('l2');
        append('/loan/l1', RETURNED[0], ['id' => 'l1']);
        $pid = startEngine($tell, static function (string $trigger): void {
            if (str_contains($trigger, 'loan-returned')) {
                usleep(2_500_000);
            }
        });
        until(static fn (): bool => count(noted()) >= 2);
        usleep(1_000_000);
        stop($pid);
        $sent = noted();
        sort($sent);
        return $sent;
        PHP);
        self::assertSame(['remind-borrower l2', 'shelve-copy copy-l1'], $got);
    }

    // blueprint-test: R11-1.stored-event-comes-before-a-due-timer
    #[DataProvider('targets')]
    public function testAStoredEventFarBehindInTheFeedIsAppliedBeforeADueTimerFires(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        store()->setup();
        $open('l1');
        $open('l2');
        // the lane of l1 is free until the feed comes to its return
        for ($n = 0; $n < 160; $n++) {
            append('/loan/o' . $n, OPENED[0], ['id' => 'o' . $n, 'copyId' => 'copy-o' . $n] + OPENED[1]);
        }
        for ($n = 0; $n < 160; $n++) {
            append('/loan/o' . $n, RETURNED[0], ['id' => 'o' . $n]);
        }
        append('/loan/l1', RETURNED[0], ['id' => 'l1']);
        $pid = startEngine($tell, static function (string $trigger): void {
            if (str_contains($trigger, 'loan-returned')) {
                usleep(400_000);
            }
        });
        $sent = static fn (): array => array_values(preg_grep('/ (copy-)?l\d$/', noted()));
        until(static fn (): bool => count($sent()) >= 2, 60_000);
        usleep(1_000_000);
        stop($pid);
        $seen = $sent();
        sort($seen);
        return $seen;
        PHP);
        self::assertSame(['remind-borrower l2', 'shelve-copy copy-l1'], $got);
    }

    // blueprint-test: R11-1.repaired-instance-applies-its-inbox-first
    #[DataProvider('targets')]
    public function testARepairedInstanceAppliesItsInboxFirst(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        base(['state' => ['id' => 'l1', 'copyId' => 'c1'], 'timers' => ['remind' => DUE], 'parked' => true]);
        records('pm_loan_watch_inbox')->insertOne(['_id' => 'l1:2', 'instance' => 'l1', 'position' => 2, 'event' => App\Shared\Process\Core::event(event(RETURNED, 2))]);
        $engine = engine($tell);
        for ($i = 0; $i < 4; $i++) {
            tick($engine);
        }
        return [noted(), record()['retired'], record()['timers']];
        PHP);
        self::assertSame([['shelve-copy c1'], true, []], $got);
    }

    // blueprint-test: R11-1.replay-fires-nothing-early
    #[DataProvider('targets')]
    public function testAReplayFiresNoTimerThatALaterEventCancels(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        store()->setup();
        for ($i = 1; $i <= 300; $i++) {
            $open('l' . $i);
        }
        for ($i = 1; $i <= 300; $i++) {
            append('/loan/l' . $i, RETURNED[0], ['id' => 'l' . $i]);
        }
        $pid = startEngine($tell);
        until(static fn (): bool => count(preg_grep('/^shelve-copy/', noted())) >= 300, 90_000);
        usleep(500_000);
        stop($pid);
        return [count(preg_grep('/^remind/', noted())), count(array_unique(preg_grep('/^shelve-copy/', noted()))), count(noted())];
        PHP);
        self::assertSame([0, 300, 300], $got);
    }

    // blueprint-test: R11-1.timer-fires-under-steady-traffic
    #[DataProvider('targets')]
    public function testATimerFiresUnderSteadyTraffic(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        base(['timers' => ['remind' => DUE]]);
        $newest = 100;
        $asked = 0;
        $engine = engine($tell, newest: static function () use (&$newest, &$asked): int {
            $asked++;
            return $newest;
        });
        $seen = [];
        for ($i = 0; $i < 6; $i++) {
            tick($engine, $newest - 15);
            $newest += 10;
            $seen[] = count(noted());
        }
        return [$seen, $asked];
        PHP);
        self::assertSame([[0, 0, 1, 1, 1, 1], 1], $got);
    }

    // blueprint-test: R11-1.halted-feed-fires-no-timer
    #[DataProvider('targets')]
    public function testAFeedThatIsBehindFiresNoTimer(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        base(['timers' => ['remind' => DUE]]);
        base(['_id' => 'l2', 'state' => ['id' => 'l2'], 'outbox' => [CHARGE]]);
        $away = false;
        $engine = engine($tell, newest: static function () use (&$away): int {
            return $away ? throw StoreFailure::unreachable('away') : 9;
        });
        for ($i = 0; $i < 4; $i++) {
            tick($engine, 8);
        }
        $seen = [noted()];
        tick($engine, 9);
        $seen[] = noted();
        base(['timers' => ['remind' => ['armingId' => 'a2'] + DUE]]);
        $away = true;
        tick($engine, 9);
        return [...$seen, noted()];
        PHP);
        self::assertSame([['charge-fine f1'], ['charge-fine f1', 'remind-borrower l1'], ['charge-fine f1', 'remind-borrower l1']], $got);
    }

    // blueprint-test: R11-1.restored-event-store-fires-no-timer
    #[DataProvider('targets')]
    public function testAnEventStoreBehindTheFeedFiresNoTimer(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        base(['timers' => ['remind' => DUE]]);
        $newest = 1;
        $engine = engine($tell, newest: static function () use (&$newest): int {
            return $newest;
        });
        $seen = [];
        // the newest event, and how far the feed is: null while it is retrying or halted
        foreach ([[1, 7], [-1, 7], [7, null], [1, null], [1, 7], [7, 7]] as [$newest, $reached]) {
            for ($i = 0; $i < 4; $i++) {
                tick($engine, $reached);
            }
            $seen[] = count(noted());
            $engine = engine($tell, newest: static function () use (&$newest): int {
                return $newest;
            });
        }
        return [$seen, noted()];
        PHP);
        self::assertSame([[0, 0, 0, 0, 0, 1], ['remind-borrower l1']], $got);
    }

    // blueprint-test: R11-1.event-between-the-two-reads-is-no-restore
    #[DataProvider('targets')]
    public function testAnEventThatIsHandledBetweenTheTwoReadsHoldsNoTimerUp(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        base(['timers' => ['remind' => DUE]]);
        $feed = 7;
        $engine = engine($tell, newest: static function () use (&$feed): int {
            $feed = 8;

            return 7;
        });
        tick($engine, $feed);
        tick($engine, $feed);
        return noted();
        PHP);
        self::assertSame(['remind-borrower l1'], $got);
    }

    // blueprint-test: R11-3.older-read-store-repeats-no-firing
    #[DataProvider('targets')]
    public function testAnOlderReadStoreRepeatsNoFiring(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        boot();
        $open('l1');
        $opened = events()[0];
        $engine = engine(Kit\commands());
        handle($engine, $opened);
        tick($engine);
        $first = count(events('library.loan.borrower-reminded'));
        records()->deleteOne(['_id' => 'l1']);
        append('/loan/l1', RENEWED[0], ['id' => 'l1'] + RENEWED[1]);
        handle($engine, $opened);
        tick($engine);
        return [$first, count(sent()), count(events('library.loan.borrower-reminded')), record()['outbox']];
        PHP);
        self::assertSame([1, 2, 1, []], $got);
    }

    // blueprint-test: R11-3.random-arming-id-stays-valid
    #[DataProvider('targets')]
    public function testARandomArmingIdOfAnOlderReleaseStaysValid(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        base(['timers' => ['remind' => ['armingId' => '6f9619ff-8b86-4d01-b42d-00cf4fc964ff'] + DUE]]);
        $engine = engine($tell);
        for ($i = 0; $i < 3; $i++) {
            tick($engine);
        }
        return [noted(), record()['timers']];
        PHP);
        self::assertSame([['remind-borrower l1'], []], $got);
    }

    // blueprint-test: R11-9.event-without-the-correlation-field-is-passed-over
    #[DataProvider('targets')]
    public function testAnEventWithoutTheCorrelationFieldIsPassedOver(string $target): void
    {
        [$status, $warnings, $opened, $same] = self::process($target, <<<'PHP'
        base(['_id' => '', 'state' => ['id' => '']]);
        $before = record('');
        store()->setup();
        foreach ([[], ['id' => null], ['id' => '']] as $n => $id) {
            append('/loan/old' . $n, RENEWED[0], $id + RENEWED[1]);
        }
        append('/loan/l1', OPENED[0], ['id' => 'l1'] + OPENED[1]);
        $pid = startEngine(static fn () => null, strict: true);
        until(static fn (): bool => record() !== null && (status(Kit\PM)['position'] ?? -1) >= store()->head());
        $status = status(Kit\PM);
        stop($pid);
        return [[$status['state'], $status['attempts']], count(preg_grep('/^WARNING/', logged())), record()['position'] === store()->head(), record('') === $before];
        PHP);
        self::assertSame([['running', 0], 3, true, true], [$status, $warnings, $opened, $same]);
    }

    /** The driver refuses an empty key in an update of a document. */
    #[DataProvider('targets')]
    public function testAnOpenValueWithAnEmptyKeyGoesThroughOutboxAndInbox(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $open = ['id' => 'f1', 'open' => (object) ['' => 4, 'a.b' => 1, '$c' => (object) ['' => 'x']]];
        Kit\Watch::$emit = static fn (): array => [['library.fine.charge-fine', $open]];
        $engine = engine(static fn (string $command, array $data) => note((string) json_encode($data)));
        instances()->setup();
        handle($engine, event(OPENED, 1));
        tick($engine);
        instances()->park('l1', App\Shared\Process\Core::event(event([RENEWED[0], $open + RENEWED[1]], 2)));
        tick($engine);
        tick($engine);
        return [noted(), record()['position'], inbox()];
        PHP);
        $sent = '{"id":"f1","open":{"":4,"a.b":1,"$c":{"":"x"}}}';
        self::assertSame([[$sent, $sent], 2, []], $got);
    }

    // blueprint-test: R11-13.null-position-is-an-older-record
    #[DataProvider('targets')]
    public function testARecordWithoutAPositionIsLiveAndOneAtMinusOneIsNot(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        instances()->setup();
        foreach (['l1' => [], 'l2' => ['position' => null], 'l3' => ['position' => -1]] as $id => $position) {
            records()->insertOne(['_id' => $id, 'state' => ['id' => $id]] + $position);
        }
        $before = record('l3');
        $engine = engine(static fn () => null);
        foreach (['l1', 'l2', 'l3'] as $n => $id) {
            handle($engine, event([RENEWED[0], ['id' => $id, 'remindAt' => '2099-01-01T00:00:00.000Z'] + RENEWED[1]], $n + 5, $id));
        }
        $of = static fn (string $id): array => [array_keys((array) record($id)['timers']), record($id)['position']];
        return [$of('l1'), $of('l2'), record('l3') === $before];
        PHP);
        self::assertSame([[['remind'], 5], [['remind'], 6], true], $got);
    }

    // blueprint-test: R11-13.timer-keeps-a-missing-position
    #[DataProvider('targets')]
    public function testATimerLeavesTheMissingPositionOfAnOlderRecordOut(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        instances()->setup();
        foreach (['l1' => [], 'l2' => ['position' => null]] as $id => $position) {
            records()->insertOne(['_id' => $id, 'state' => ['id' => $id, 'copyId' => 'copy-' . $id], 'timers' => ['remind' => DUE]] + $position);
        }
        $engine = engine($tell);
        tick($engine);
        tick($engine);
        $fired = noted();
        sort($fired);
        $between = [array_key_exists('position', record('l1')), record('l2')['position'], record('l1')['timers'], record('l2')['timers']];
        foreach (['l1', 'l2'] as $n => $id) {
            handle($engine, event([RENEWED[0], ['id' => $id, 'remindAt' => '2099-01-01T00:00:00.000Z'] + RENEWED[1]], $n + 5, $id));
        }
        $of = static fn (string $id): array => [record($id)['timers']['remind']['due'] ?? null, record($id)['position']];
        return [$fired, $between, $of('l1'), $of('l2')];
        PHP);
        $armed = '2099-01-01T00:00:00.000Z';
        self::assertSame([['remind-borrower l1', 'remind-borrower l2'], [false, null, [], []], [$armed, 5], [$armed, 6]], $got);
    }

    // blueprint-test: R11-13.skipped-start-is-no-start
    #[DataProvider('targets')]
    public function testASkippedStartIsNoStart(string $target): void
    {
        $got = self::process($target, self::LOANS . <<<'PHP'
        instances()->setup();
        $broken = engine($tell, static fn () => throw new RuntimeException('real'));
        handle($broken, event(OPENED, 1));
        $halted = record()['halted']['event']['id'];
        $skipped = instances()->skipInstance('l1', $halted)['ok'];
        $engine = engine($tell);
        tick($engine);
        handle($engine, event([RENEWED[0], ['remindAt' => '2020-01-01T00:00:00.000Z'] + RENEWED[1]], 2));
        tick($engine);
        tick($engine);
        $between = [record()['timers'], noted()];
        handle($engine, event(OPENED, 3));
        return [$halted, $skipped, $between, array_keys(record()['timers'])];
        PHP);
        self::assertSame(['1', true, [[], []], ['remind']], $got);
    }
}
