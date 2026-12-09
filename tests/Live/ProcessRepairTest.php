<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** Halted instances: who counts as one, and what `ops retry-instance` and `ops skip-instance` do (1002 sections 12 and 13). */
final class ProcessRepairTest extends ProcessTestCase
{
    // blueprint-test: R3-10.halted-false-is-live
    #[DataProvider('targets')]
    public function testHaltedFalseIsLive(string $target): void
    {
        [$halted, $sent, $idle] = self::process($target, <<<'PHP'
        base(['_id' => 'owes', 'halted' => false, 'outbox' => [CHARGE]]);
        base(['_id' => 'idle', 'halted' => false]);
        $engine = engine(static fn (string $command) => note($command));
        $halted = instances()->haltedInstances();
        tick($engine);
        handle($engine, event(RENEWED, 9, 'idle'));
        return [$halted, noted(), record('idle')];
        PHP);
        self::assertSame([[], ['charge-fine'], 9], [$halted, $sent, $idle['position']]);
        self::assertArrayNotHasKey('parked', $idle);
    }

    // blueprint-test: R3-10.older-halt-shapes-are-halts
    #[DataProvider('targets')]
    public function testOlderHaltShapesAreHalts(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $got = [];
        foreach ([true, 'boom'] as $halted) {
            base(['outbox' => [CHARGE], 'halted' => $halted]);
            $listed = instances()->haltedInstances();
            tick(engine());
            $got[] = [count($listed), $listed[0]['command'], $listed[0]['attempts'], $listed[0]['error'], noted()];
        }
        return $got;
        PHP);
        $command = ['id' => 'loan-watch:l1:1:0', 'type' => 'charge-fine'];
        self::assertSame([[1, $command, 3, 'unknown', []], [1, $command, 3, 'boom', []]], $got);
    }

    private const TIMER_HALT = <<<'PHP'
    base([
        'timers' => ['remind' => ['armingId' => $input] + DUE, 'overdue' => ['armingId' => 'a2', 'due' => '2099-02-01T00:00:00.000Z']],
        'halted' => ['event' => ['id' => 'a1', 'type' => 'timer:remind']] + HALT, 'stepFailures' => 3, 'failingStep' => 'timer:remind:a1',
    ]);
    PHP;

    // blueprint-test: R3-11.skip-of-a-timer-halt-drops-the-arming
    #[DataProvider('targets')]
    public function testASkippedTimerIsDisarmed(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::PROCESS . self::TIMER_HALT, 'a1');
            self::assertSame(0, $app->ops('skip-instance', 'pm_loan_watch_1', 'l1', 'a1')['code']);
            $doc = $app->ask(self::PROCESS . "tick(engine());\nreturn record();");
            self::assertSame([['overdue' => ['armingId' => 'a2', 'due' => '2099-02-01T00:00:00.000Z']], '2099-02-01T00:00:00.000Z', null, []], [$doc['timers'], $doc['nextDue'], $doc['halted'], $doc['outbox']]);
            self::assertSame([], array_intersect_key($doc, ['stepFailures' => 1, 'failingStep' => 1]));
        });
    }

    // blueprint-test: R3-11.skip-keeps-a-newer-arming
    #[DataProvider('targets')]
    public function testASkipKeepsANewerArming(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::PROCESS . self::TIMER_HALT, 'a9');
            self::assertSame(0, $app->ops('skip-instance', 'pm_loan_watch_1', 'l1', 'a1')['code']);
            $doc = $app->ask(self::PROCESS . 'return record();');
            self::assertSame([null, 'a9'], [$doc['halted'], $doc['timers']['remind']['armingId']]);
            self::assertSame([], array_intersect_key($doc, ['stepFailures' => 1, 'failingStep' => 1]));
        });
    }

    // blueprint-test: R3-11.skip-of-an-event-halt-drops-the-parked-event
    #[DataProvider('targets')]
    public function testASkippedEventLeavesTheInbox(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::PROCESS . <<<'PHP'
            base();
            instances()->park('l1', App\Shared\Process\Core::event(event(OVERDUE, 2)));
            instances()->park('l1', App\Shared\Process\Core::event(event(HELD, 3)));
            aside(['$set' => ['halted' => ['event' => ['id' => '2', 'type' => 'library.loan.loan-overdue']] + HALT, 'stepFailures' => 3, 'failingStep' => 'event:2']]);
            PHP);
            self::assertSame(0, $app->ops('skip-instance', 'pm_loan_watch_1', 'l1', '2')['code']);
            [$after, $inbox, $doc, $left, $sent] = $app->ask(self::PROCESS . <<<'PHP'
            $after = [record(), array_column(inbox(), '_id')];
            $engine = engine();
            tick($engine);
            tick($engine);
            return [...$after, record(), inbox(), noted()];
            PHP);
            self::assertSame([null, true, ['l1:3']], [$after['halted'], $after['parked'], $inbox]);
            self::assertSame([], array_intersect_key($after, ['stepFailures' => 1, 'failingStep' => 1]));
            self::assertSame([3, [], [], []], [$doc['position'], $left, $doc['outbox'], $sent]);
            self::assertArrayNotHasKey('parked', $doc);
        });
    }

    // blueprint-test: R3-11.timer-step-halts-naming-its-arming
    #[DataProvider('targets')]
    public function testATimerThatHaltsNamesItsArming(string $target): void
    {
        [$doc, $runs] = self::process($target, <<<'PHP'
        base(['timers' => ['remind' => DUE]]);
        $runs = 0;
        $engine = engine(null, static function () use (&$runs): void {
            $runs++;
            throw new RuntimeException('real');
        });
        for ($n = 0; $n < 5; $n++) {
            tick($engine);
        }
        return [record(), $runs];
        PHP);
        self::assertSame([3, ['id' => 'a1', 'type' => 'timer:remind'], null, 3, 'timer:remind:a1', 3], [$runs, $doc['halted']['event'], $doc['halted']['command'], $doc['halted']['attempts'], $doc['failingStep'], $doc['stepFailures']]);
    }

    // blueprint-test: P1002-13.skip-instance-refuses-another-id
    #[DataProvider('targets')]
    public function testASkipOfAnotherIdIsRefused(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            foreach (['command' => "['command' => ['id' => CHARGE['id'], 'type' => 'charge-fine'], 'event' => null]", 'event' => "['event' => ['id' => '7', 'type' => 'library.loan.loan-renewed']]"] as $on => $halt) {
                $before = $app->ask(self::PROCESS . "base(['outbox' => [CHARGE], 'halted' => {$halt} + HALT]);\nreturn record();");
                $answer = $app->ops('skip-instance', 'pm_loan_watch_1', 'l1', 'wrong');
                self::assertSame([1, 'WRONG_EVENT'], [$answer['code'], $answer['answer']['error']], $on);
                self::assertSame($before, $app->ask(self::PROCESS . 'return record();'), $on);
            }
        });
    }

    /** What release 0.2.0 stores: the same fields, inbox entries without an id, armings it derived itself. */
    #[DataProvider('targets')]
    public function testAnInstanceOfThePreviousReleaseGoesOn(string $target): void
    {
        [$sent, $doc, $inbox] = self::process($target, <<<'PHP'
        base(['timers' => ['remind' => ['armingId' => '5b1a7f7e-0000-5000-8000-000000000001', 'due' => '2020-01-01T00:00:00.000Z']], 'outbox' => [CHARGE], 'failures' => 1, 'parked' => true]);
        records('pm_loan_watch_inbox')->insertOne(['_id' => 'l1:2', 'instance' => 'l1', 'position' => 2, 'event' => ['position' => 2, 'type' => HELD[0], 'name' => 'hold-placed', 'data' => ['id' => 'l1'] + HELD[1], 'time' => '2026-01-01T00:00:02.000Z']]);
        instances()->setup();
        $engine = engine();
        for ($n = 0; $n < 4; $n++) {
            tick($engine);
        }
        return [noted(), record(), inbox()];
        PHP);
        self::assertSame(['sent loan-watch:l1:1:0', 'sent loan-watch:l1:5b1a7f7e-0000-5000-8000-000000000001:0'], $sent);
        self::assertSame([2, 'r2', [], []], [$doc['position'], $doc['state']['heldFor'], $doc['timers'], $inbox]);
    }
}
