<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The steps of an instance: what a commit writes beside other writers, and the position before the first event (R3-2, R6-1). */
final class ProcessStepTest extends ProcessTestCase
{
    /** A step as a lane computes it from the record it read. */
    private const STEPS = <<<'PHP'
    use App\Shared\Process\Core;
    $watch = new App\Process\LoanWatchProcess();
    $read = static fn (): ?array => Core::stored($watch, record());
    $step = static fn (?array $doc, array $of, int $n): array => Core::onEvent($watch, $doc, Core::event(event($of, $n)));
    $ids = static fn (): array => array_column(record()['outbox'], 'id');

    PHP;

    // blueprint-test: R3-2.failed-first-event-zero-is-applied-on-retry
    #[DataProvider('targets')]
    public function testAFirstEventAtZeroIsAppliedAfterAFailure(string $target): void
    {
        $doc = self::process($target, <<<'PHP'
        instances()->setup();
        $runs = 0;
        handle(engine(null, static function () use (&$runs): void {
            if (++$runs === 1) {
                note(json_encode(record()));
                throw new RuntimeException('once');
            }
        }), event(OPENED, 0));
        return record();
        PHP);
        self::assertSame([0, '2099-02-01T00:00:00.000Z'], [$doc['position'], $doc['state']['deadline']]);
        self::assertArrayNotHasKey('stepFailures', $doc);
        self::assertArrayNotHasKey('failingStep', $doc);
    }

    // blueprint-test: R3-2.halted-first-event-zero-keeps-no-position
    #[DataProvider('targets')]
    public function testAHaltOnTheFirstEventKeepsNoPosition(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $halted = $app->ask(self::PROCESS . <<<'PHP'
            instances()->setup();
            handle(engine(null, static fn () => throw new RuntimeException('always')), event(OPENED, 0));
            return record();
            PHP);
            self::assertSame([-1, 3], [$halted['position'], $halted['halted']['attempts']]);
            self::assertSame(0, $app->ops('retry-instance', 'pm_loan_watch_1', 'l1')['code']);
            [$doc, $inbox] = $app->ask(self::PROCESS . <<<'PHP'
            $engine = engine();
            tick($engine);
            tick($engine);
            return [record(), inbox()];
            PHP);
            self::assertSame([0, '2099-02-01T00:00:00.000Z', null, []], [$doc['position'], $doc['state']['deadline'], $doc['halted'], $inbox]);
            self::assertArrayNotHasKey('parked', $doc);
        });
    }

    // blueprint-test: R3-2.missing-position-reads-as-minus-one
    #[DataProvider('targets')]
    public function testAMissingPositionIsBeforeEventZero(string $target): void
    {
        $doc = self::process($target, <<<'PHP'
        base([], ['position']);
        handle(engine(), event(RENEWED, 0));
        return record();
        PHP);
        self::assertSame([0, '2099-01-01T00:00:00.000Z'], [$doc['position'], $doc['timers']['remind']['due']]);
    }

    // blueprint-test: R3-12.another-step-starts-at-one
    #[DataProvider('targets')]
    public function testAnotherStepStartsItsCountAtOne(string $target): void
    {
        $doc = self::process($target, <<<'PHP'
        base(['stepFailures' => 2, 'failingStep' => 'timer:remind:a1']);
        $runs = 0;
        handle(engine(null, static function () use (&$runs): void {
            if (++$runs <= 2) {
                throw new RuntimeException('twice');
            }
        }), event(RENEWED, 7));
        return record();
        PHP);
        self::assertSame([7, null], [$doc['position'], $doc['halted']]);
        self::assertArrayNotHasKey('stepFailures', $doc);
        self::assertArrayNotHasKey('failingStep', $doc);
    }

    // blueprint-test: R5-1.sent-command-is-pulled-alone
    #[DataProvider('targets')]
    public function testASentCommandIsPulledAlone(string $target): void
    {
        [$doc, $sent] = self::process($target, <<<'PHP'
        base(['position' => 10, 'outbox' => [CHARGE]]);
        dispatch(engine(static function (string $command, array $data, string $id): void {
            note($id);
            aside(['$set' => ['position' => 25, 'timers.overdue' => ['armingId' => 'a9', 'due' => '2099-02-01T00:00:00.000Z']], '$push' => ['outbox' => ['id' => 'loan-watch:l1:25:0'] + CHARGE]]);
        }));
        return [record(), noted()];
        PHP);
        self::assertSame([25, 'a9', ['loan-watch:l1:25:0'], ['loan-watch:l1:1:0']], [$doc['position'], $doc['timers']['overdue']['armingId'], array_column($doc['outbox'], 'id'), $sent]);
    }

    // blueprint-test: R5-1.sent-command-clears-only-its-count
    #[DataProvider('targets')]
    public function testASentCommandTakesItsCountInOneUpdate(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE, ['id' => 'loan-watch:l1:1:1'] + CHARGE], 'failures' => 2]);
        $after = [];
        after('update', 'pm_loan_watch', static function () use (&$after): void {
            $after[] = [array_column(record()['outbox'], 'id'), record()['failures'] ?? null];
        });
        dispatch(engine(static function (string $command, array $data, string $id): void {
            if ($id !== CHARGE['id']) {
                throw StoreFailure::unreachable('away');
            }
        }));
        return $after;
        PHP);
        self::assertSame([[['loan-watch:l1:1:1'], null]], $got);
    }

    // blueprint-test: R5-3.step-count-survives-a-store-outage
    #[DataProvider('targets')]
    public function testTheCountOfAStepSurvivesAnOutage(string $target): void
    {
        [$doc, $runs] = self::process($target, <<<'PHP'
        base();
        $runs = 0;
        loseWrites();
        handle(engine(null, static function () use (&$runs): void {
            $runs++;
            throw new RuntimeException('real');
        }), event(RENEWED, 2));
        return [record(), $runs];
        PHP);
        self::assertSame([3, 3, 3], [$doc['stepFailures'], $doc['halted']['attempts'], $runs]);
    }

    // blueprint-test: R5-3.send-count-survives-a-store-outage
    #[DataProvider('targets')]
    public function testTheCountOfASendSurvivesAnOutage(string $target): void
    {
        [$doc, $sends] = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE]]);
        loseWrites();
        $engine = engine(static function (): void {
            note('send');
            throw new RuntimeException('real');
        });
        while (dispatch($engine) !== null) {
        }
        dispatch($engine);
        return [record(), count(noted())];
        PHP);
        self::assertSame([3, 3, 3], [$doc['failures'], $doc['halted']['attempts'], $sends]);
    }

    // blueprint-test: R6-1.stale-step-keeps-queued-command
    #[DataProvider('targets')]
    public function testAStaleStepKeepsAQueuedCommand(string $target): void
    {
        $got = self::process($target, self::STEPS . <<<'PHP'
        base(['position' => 10]);
        [$a, $b] = [$read(), $read()];
        $applied = [instances()->commit($step($a, OVERDUE, 11), ['position' => 11]), instances()->commit($step($b, RENEWED, 12), ['position' => 12])];
        return [$applied, record()['position'], $ids()];
        PHP);
        self::assertSame([[true, true], 12, ['loan-watch:l1:11:0']], $got);
    }

    // blueprint-test: R6-1.stale-step-resends-nothing
    #[DataProvider('targets')]
    public function testAStaleStepPutsNoSentCommandBack(string $target): void
    {
        $got = self::process($target, self::STEPS . <<<'PHP'
        base(['outbox' => [CHARGE]]);
        $doc = $read();
        instances()->sent('l1', CHARGE['id']);
        return [instances()->commit($step($doc, RENEWED, 13), ['position' => 13]), record()['position'], $ids()];
        PHP);
        self::assertSame([true, 13, []], $got);
    }

    // blueprint-test: R6-1.applied-step-is-refused
    #[DataProvider('targets')]
    public function testAnOlderStepIsRefused(string $target): void
    {
        [$applied, $before, $after] = self::process($target, self::STEPS . <<<'PHP'
        base(['position' => 10]);
        $late = $step($read(), OVERDUE, 12);
        base(['position' => 13]);
        $before = record();
        return [instances()->commit($late, ['position' => 12]), $before, record()];
        PHP);
        self::assertFalse($applied);
        self::assertSame($before, $after);
    }

    // blueprint-test: R6-1.stale-timer-step-fires-nothing
    #[DataProvider('targets')]
    public function testAStaleTimerStepFiresNothing(string $target): void
    {
        $got = self::process($target, self::STEPS . <<<'PHP'
        base(['position' => 10, 'timers' => ['remind' => DUE]]);
        $doc = $read();
        $firing = Core::onTimer($watch, $doc, 'remind', 'a1');
        $first = instances()->commit($step($doc, HELD, 11), ['position' => 11]);
        $second = instances()->commit($firing, ['position' => 10, 'timer' => 'remind', 'armingId' => 'a1']);
        return [$first, $second, record()['position'], record()['state']['heldFor'], record()['timers']['remind']['armingId'], $ids()];
        PHP);
        self::assertSame([true, false, 11, 'r2', 'a1', []], $got);
    }

    // blueprint-test: R6-1.step-keeps-the-send-count
    #[DataProvider('targets')]
    public function testAStepKeepsTheCountOfTheSends(string $target): void
    {
        [$doc, $sends] = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE]]);
        $engine = engine(static function (): void {
            note('send');
            throw new RuntimeException('real');
        });
        dispatch($engine);
        handle($engine, event(RENEWED, 2));
        while (dispatch($engine) !== null) {
        }
        tick($engine);
        return [record(), count(noted())];
        PHP);
        self::assertSame([3, 3, ['id' => 'loan-watch:l1:1:0', 'type' => 'charge-fine'], 2], [$sends, $doc['failures'], $doc['halted']['command'], $doc['position']]);
    }

    // blueprint-test: R6-1.steps-are-guarded-on-the-real-store
    #[DataProvider('targets')]
    public function testStepsAreGuardedOnTheRealStore(string $target): void
    {
        $got = self::process($target, self::STEPS . <<<'PHP'
        base();
        $renewed = $step($read(), RENEWED, 2);
        aside(['$push' => ['outbox' => CHARGE]]);
        $got = [[instances()->commit($renewed, ['position' => 2]), $ids(), record()['position']]];
        base();
        $late = $step($read(), RENEWED, 2);
        foreach ([['position' => 5], ['halted' => HALT]] as $other) {
            base($other);
            $before = record();
            $got[] = [instances()->commit($late, ['position' => 2]), $before === record()];
        }
        base(['timers' => ['remind' => DUE]]);
        $firing = Core::onTimer($watch, $read(), 'remind', 'a1');
        base(['timers' => ['remind' => ['armingId' => 'a9'] + DUE]]);
        $before = record();
        $got[] = [instances()->commit($firing, ['position' => 1, 'timer' => 'remind', 'armingId' => 'a1']), $before === record()];
        return $got;
        PHP);
        self::assertSame([[true, ['loan-watch:l1:1:0'], 2], [false, true], [false, true], [false, true]], $got);
    }

    // blueprint-test: R6-1.rival-first-step-is-kept
    #[DataProvider('targets')]
    public function testTheFirstStepOfARivalIsKept(string $target): void
    {
        $got = self::process($target, self::STEPS . <<<'PHP'
        instances()->setup();
        [$one, $two] = [$step(null, OPENED, 1), $step(null, [OPENED[0], ['copyId' => 'c2'] + OPENED[1]], 1)];
        return [instances()->commit($one, ['position' => 1]), instances()->commit($two, ['position' => 1]), records()->countDocuments(), record()['position'], record()['state']['copyId']];
        PHP);
        self::assertSame([true, false, 1, 1, 'c1'], $got);
    }

    // blueprint-test: R7-16.null-date-cancels-the-arming
    #[DataProvider('targets')]
    public function testANullDateCancelsTheArming(string $target): void
    {
        [$doc, $sent, $log] = self::process($target, <<<'PHP'
        base(['timers' => ['remind' => DUE]]);
        $engine = engine();
        handle($engine, event([RENEWED[0], ['remindAt' => null] + RENEWED[1]], 2));
        tick($engine);
        return [record(), noted(), logged()];
        PHP);
        self::assertSame([2, [], null, [], []], [$doc['position'], $doc['timers'], $doc['nextDue'], $doc['outbox'], $sent]);
        $warnings = array_values(array_filter($log, static fn (string $l): bool => str_starts_with($l, 'WARNING')));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('remind', $warnings[0]);
    }
}
