<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The instances of a process manager on a real MongoDB: each lane writes only what is its own (0006, R6). */
final class ProcessTest extends ProcessTestCase
{
    // blueprint-test: R6-2a.event-on-a-halted-instance-is-parked
    #[DataProvider('targets')]
    public function testAnEventOnAHaltedInstanceIsParked(string $target): void
    {
        [$doc, $inbox] = self::process($target, <<<'PHP'
        base();
        before('update', 'pm_loan_watch', static fn () => aside(['$set' => ['halted' => HALT]]));
        handle(engine(), event(RENEWED, 2));
        return [record(), inbox()];
        PHP);
        self::assertSame([1, self::HALTED, true], [$doc['position'], $doc['halted'], $doc['parked']]);
        self::assertSame([['l1:2', 'l1', 2]], array_map(static fn (array $e): array => [$e['_id'], $e['instance'], $e['position']], $inbox));
        self::assertSame('library.loan.loan-renewed', $inbox[0]['event']['type']);
    }

    // blueprint-test: R6-2a.timer-on-a-halted-instance-fires-nothing
    #[DataProvider('targets')]
    public function testATimerOnAHaltedInstanceFiresNothing(string $target): void
    {
        $doc = self::process($target, <<<'PHP'
        base(['timers' => ['remind' => DUE]]);
        before('update', 'pm_loan_watch', static fn () => aside(['$set' => ['halted' => HALT]]));
        tick(engine());
        return record();
        PHP);
        self::assertSame([[], 'a1', self::HALTED], [$doc['outbox'], $doc['timers']['remind']['armingId'], $doc['halted']]);
    }

    // blueprint-test: R6-2b.two-workers-fire-one-arming-once
    #[DataProvider('targets')]
    public function testTwoWorkersFireOneArmingOnce(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        use App\Shared\Process\Core;
        base(['timers' => ['remind' => DUE]]);
        $manager = new App\Process\LoanWatchProcess();
        $step = static fn (): array => Core::onTimer($manager, Core::stored($manager, record()), 'remind', 'a1');
        [$one, $two] = [$step(), $step()];
        $guard = ['position' => 1, 'timer' => 'remind', 'armingId' => 'a1'];
        return [instances()->commit($one, $guard), instances()->commit($two, $guard), array_column(record()['outbox'], 'id')];
        PHP);
        self::assertSame([true, false, ['loan-watch:l1:a1:0']], $got);
    }

    // blueprint-test: R6-2c.lost-races-end-transient
    #[DataProvider('targets')]
    public function testLostRacesEndAsTransient(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base();
        before('update', 'pm_loan_watch', static fn () => aside(['$set' => ['position' => 99]]), 0);
        after('update', 'pm_loan_watch', static fn () => aside(['$set' => ['position' => 1]]));
        try {
            handle(engine(), event(RENEWED, 2));
            $kind = 'no failure';
        } catch (Throwable $e) {
            $kind = Failure::classify($e)->value;
        }
        $doc = record();
        return [hooks()->seen['update pm_loan_watch'], $kind, array_key_exists('stepFailures', $doc), $doc['halted'], $doc['position']];
        PHP);
        self::assertSame([16, 'transient', false, null, 1], $got);
    }

    // blueprint-test: R6-2d.new-record-has-halted-and-outbox
    #[DataProvider('targets')]
    public function testANewRecordHasHaltedAndOutbox(string $target): void
    {
        $doc = self::process($target, "handle(engine(), event(OPENED, 1));\nreturn record();");
        self::assertArrayHasKey('halted', $doc);
        self::assertSame([null, [], 1], [$doc['halted'], $doc['outbox'], $doc['position']]);
    }

    // blueprint-test: R6-2e.legacy-halted-false-stays-as-stored
    #[DataProvider('targets')]
    public function testAHaltedFalseOfAnOlderReleaseStays(string $target): void
    {
        $doc = self::process($target, "base(['halted' => false]);\nhandle(engine(), event(RENEWED, 2));\nreturn record();");
        self::assertSame([2, false], [$doc['position'], $doc['halted']]);
    }

    // blueprint-test: R6-2e.revived-instance-keeps-unsent-commands
    #[DataProvider('targets')]
    public function testARevivedInstanceKeepsItsUnsentCommands(string $target): void
    {
        $doc = self::process($target, "base(['retired' => true, 'retiredAt' => 1, 'outbox' => [CHARGE], 'failures' => 2]);\nhandle(engine(), event(OPENED, 2));\nreturn record();");
        self::assertSame([2, false, ['loan-watch:l1:1:0'], 2], [$doc['position'], $doc['retired'], array_column($doc['outbox'], 'id'), $doc['failures']]);
    }

    // blueprint-test: R6-2f.timer-fires-on-record-without-position
    #[DataProvider('targets')]
    public function testATimerFiresOnARecordWithoutAPosition(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['timers' => ['remind' => DUE]], ['position']);
        $hold = engine(static fn () => throw StoreFailure::unreachable('away'));
        tick($hold);
        $first = array_column(record()['outbox'], 'id');
        tick($hold);
        return [$first, array_column(record()['outbox'], 'id')];
        PHP);
        self::assertSame([['loan-watch:l1:a1:0'], ['loan-watch:l1:a1:0']], $got);
    }

    // blueprint-test: R6-3.failed-send-keeps-a-queued-command
    #[DataProvider('targets')]
    public function testAFailedSendKeepsACommandQueuedMeanwhile(string $target): void
    {
        $doc = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE]]);
        dispatch(engine(static function (): void {
            handle(engine(), event(OVERDUE, 13));
            throw new RuntimeException('real');
        }));
        return record();
        PHP);
        self::assertSame([['loan-watch:l1:1:0', 'loan-watch:l1:13:0'], 1, 13], [array_column($doc['outbox'], 'id'), $doc['failures'], $doc['position']]);
    }

    // blueprint-test: R6-3.park-and-repair-keep-each-other
    #[DataProvider('targets')]
    public function testAParkAndARepairKeepEachOther(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $look = static fn (): array => [record()['halted'], record()['parked'] ?? null, array_column(inbox(), '_id')];
        base(['halted' => HALT]);
        before('update', 'pm_loan_watch_inbox', static fn () => instances()->retryInstance('l1'));
        handle(engine(), event(RENEWED, 12));
        $seen = [$look()];
        records('pm_loan_watch_inbox')->deleteMany([]);
        base(['halted' => HALT]);
        hooks()->seen = [];
        hooks()->before = [];
        before('update', 'pm_loan_watch', static fn () => handle(engine(), event(RENEWED, 12)));
        instances()->retryInstance('l1');
        return [...$seen, $look()];
        PHP);
        self::assertSame([[null, true, ['l1:12']], [null, true, ['l1:12']]], $got);
    }

    // blueprint-test: R6-3.drain-keeps-a-late-park
    #[DataProvider('targets')]
    public function testADrainKeepsALatePark(string $target): void
    {
        $doc = self::process($target, <<<'PHP'
        base(['parked' => true]);
        before('update', 'pm_loan_watch', static fn () => instances()->park('l1', App\Shared\Process\Core::event(event(RENEWED, 2))));
        for ($n = 0; $n < 4; $n++) {
            tick(engine());
        }
        return record() + ['inbox' => inbox()];
        PHP);
        self::assertSame([2, []], [$doc['position'], $doc['inbox']]);
        self::assertArrayNotHasKey('parked', $doc);
    }

    // blueprint-test: R6-3.skip-keeps-a-late-park
    #[DataProvider('targets')]
    public function testASkipKeepsALatePark(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        use App\Shared\Process\Core;
        base(['halted' => ['event' => ['id' => '2', 'type' => 'library.loan.loan-renewed']] + HALT, 'stepFailures' => 3, 'failingStep' => 'event:2']);
        instances()->park('l1', Core::event(event(RENEWED, 2)));
        after('delete', 'pm_loan_watch_inbox', static function (): void {
            static $done = false;
            if (!$done) {
                $done = true;
                instances()->park('l1', Core::event(event(HELD, 3)));
            }
        });
        $answer = instances()->skipInstance('l1', '2');
        $before = [$answer['ok'], record()['halted'], record()['parked'] ?? null, array_column(inbox(), '_id')];
        for ($n = 0; $n < 4; $n++) {
            tick(engine());
        }
        $doc = record();
        return [$before, [$doc['position'], count(inbox()), array_key_exists('parked', $doc), $doc['timers']]];
        PHP);
        self::assertSame([[true, null, true, ['l1:3']], [3, 0, false, []]], $got);
    }

    // blueprint-test: R6-3.step-forgives-only-its-own-count
    #[DataProvider('targets')]
    public function testAStepForgivesOnlyItsOwnCount(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $got = [];
        foreach ([['stepFailures' => 2, 'failingStep' => 'timer:remind:a1'], ['stepFailures' => 1, 'failingStep' => 'event:2']] as $count) {
            base($count);
            handle(engine(), event(RENEWED, 2));
            $got[] = [record()['position'], array_intersect_key(record(), ['stepFailures' => 1, 'failingStep' => 1])];
        }
        return $got;
        PHP);
        self::assertSame(2, $got[0][0]);
        self::assertEquals(['stepFailures' => 2, 'failingStep' => 'timer:remind:a1'], $got[0][1]);
        self::assertSame([2, []], $got[1]);
    }

    // blueprint-test: R6-3.failed-step-keeps-a-queued-command
    #[DataProvider('targets')]
    public function testAFailedStepKeepsACommandQueuedMeanwhile(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base();
        $runs = 0;
        $engine = engine(null, static function () use (&$runs): void {
            if (++$runs === 1) {
                aside(['$push' => ['outbox' => CHARGE]]);
                throw new RuntimeException('once');
            }
        });
        $first = ($engine->subscriptions(static fn (array $e): StoredEvent => StoredEvent::fromArray($e))[0]->handle)(event(RENEWED, 2));
        $between = record();
        handle($engine, event(RENEWED, 2));
        $doc = record();
        return [[$between['stepFailures'], array_column($between['outbox'], 'id')], [$doc['position'], isset($doc['stepFailures']), isset($doc['failingStep']), array_column($doc['outbox'], 'id')]];
        PHP);
        self::assertSame([[1, ['loan-watch:l1:1:0']], [2, false, false, ['loan-watch:l1:1:0']]], $got);
    }

    // blueprint-test: R6-3.no-lane-writes-the-whole-record
    #[DataProvider('targets')]
    public function testNoLaneWritesTheWholeRecord(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE], 'probe' => 1]);
        $fresh = App\Shared\Process\Core::fresh(new App\Process\LoanWatchProcess(), 'l1');
        $away = engine(static fn () => throw StoreFailure::unreachable('away'));
        $seen = [];
        $do = static function (string $what, Closure $act) use (&$seen): void {
            $act();
            $seen[$what] = record()['probe'] ?? null;
        };
        $do('event', static fn () => handle($away, event(RENEWED, 2)));
        aside(['$set' => ['timers.remind' => DUE, 'nextDue' => DUE['due']]]);
        $do('timer', static fn () => tick($away));
        $do('sent', static fn () => instances()->sent('l1', CHARGE['id']));
        $left = array_column(record()['outbox'], 'id');
        $do('counted send', static fn () => dispatch(engine(static fn () => throw new RuntimeException('real'))));
        $do('counted step', static fn () => instances()->strike('l1', ['stepFailures' => 1, 'failingStep' => 'event:3'], $fresh));
        $do('halt', static fn () => instances()->haltProcess('l1', ['error' => 'first', 'command' => null, 'event' => null, 'attempts' => 3], $fresh));
        $do('second halt', static fn () => instances()->haltProcess('l1', ['error' => 'second', 'command' => null, 'event' => null, 'attempts' => 3], $fresh));
        $error = record()['halted']['error'];
        $do('retry', static fn () => instances()->retryInstance('l1'));
        return [$seen, $left, $error, record()['halted']];
        PHP);
        self::assertSame(array_fill_keys(['event', 'timer', 'sent', 'counted send', 'counted step', 'halt', 'second halt', 'retry'], 1), $got[0]);
        self::assertSame([['loan-watch:l1:a1:0'], 'first', null], array_slice($got, 1));
    }

    // blueprint-test: R6-3.skip-removes-only-the-named-command
    #[DataProvider('targets')]
    public function testASkipRemovesOnlyTheNamedCommand(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::PROCESS . "base(['outbox' => [CHARGE, ['id' => 'loan-watch:l1:1:1'] + CHARGE], 'halted' => ['command' => ['id' => CHARGE['id'], 'type' => 'charge-fine'], 'event' => null] + HALT, 'failures' => 3]);");
            $app->ask(self::PROCESS . <<<'PHP'
            before('update', 'pm_loan_watch', static fn () => aside(['$push' => ['outbox' => ['id' => 'loan-watch:l1:2:0'] + CHARGE]]));
            $answer = instances()->skipInstance('l1', CHARGE['id']);
            PHP);
            $doc = $app->ask(self::PROCESS . 'return record();');
            self::assertSame([['loan-watch:l1:1:1', 'loan-watch:l1:2:0'], null], [array_column($doc['outbox'], 'id'), $doc['halted']]);
            self::assertArrayNotHasKey('failures', $doc);
            $app->ask(self::PROCESS . "base(['outbox' => [CHARGE, ['id' => 'loan-watch:l1:1:1'] + CHARGE], 'halted' => ['command' => ['id' => CHARGE['id'], 'type' => 'charge-fine'], 'event' => null] + HALT]);");
            self::assertSame(0, $app->ops('skip-instance', 'pm_loan_watch_1', 'l1', 'loan-watch:l1:1:0')['code']);
            self::assertSame(['loan-watch:l1:1:1'], array_column($app->ask(self::PROCESS . 'return record();')['outbox'], 'id'));
        });
    }

    // blueprint-test: R6-6.step-throw-counts-on-instance
    #[DataProvider('targets')]
    public function testAThrowInAStepCountsOnTheInstance(string $target): void
    {
        [$doc, $inbox] = self::process($target, <<<'PHP'
        base();
        handle(engine(null, static fn () => throw new Error('boom')), event(RENEWED, 2));
        return [record(), array_column(inbox(), '_id')];
        PHP);
        self::assertSame([3, 'event:2', 3, '2', 1, ['l1:2']], [$doc['stepFailures'], $doc['failingStep'], $doc['halted']['attempts'], $doc['halted']['event']['id'], $doc['position'], $inbox]);
        self::assertStringContainsString('boom', $doc['halted']['error']);
    }

    // blueprint-test: R6-6.send-throw-counts-on-instance
    #[DataProvider('targets')]
    public function testAThrowInASendCountsOnTheInstance(string $target): void
    {
        [$doc, $sends] = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE]]);
        $sends = 0;
        $engine = engine(static function () use (&$sends): void {
            $sends++;
            throw new Error('boom');
        });
        while (dispatch($engine) !== null) {
        }
        dispatch($engine);
        return [record(), $sends];
        PHP);
        self::assertSame([3, 3, 3, 'loan-watch:l1:1:0', ['loan-watch:l1:1:0']], [$sends, $doc['failures'], $doc['halted']['attempts'], $doc['halted']['command']['id'], array_column($doc['outbox'], 'id')]);
        self::assertStringContainsString('boom', $doc['halted']['error']);
    }

    // blueprint-test: R6-6.stop-in-a-step-is-not-counted
    #[DataProvider('targets')]
    public function testAStopInAStepIsNotCounted(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $stop = static fn () => throw new Amp\CancelledException();
        base();
        try {
            handle(engine(null, $stop), event(RENEWED, 2));
            $kind = 'no failure';
        } catch (Throwable $e) {
            $kind = Failure::classify($e)->value;
        }
        $step = record();
        base(['outbox' => [CHARGE]]);
        $engine = engine($stop);
        for ($n = 0; $n < 5; $n++) {
            dispatch($engine);
        }
        $counted = static fn (array $doc): array => array_intersect_key($doc, ['stepFailures' => 1, 'failingStep' => 1, 'failures' => 1]);
        return [$kind, $counted($step), $step['halted'], $counted(record()), record()['halted']];
        PHP);
        self::assertSame(['transient', [], null, [], null], $got);
    }

    // blueprint-test: R6-6.cause-chain-is-read-32-links-deep
    #[DataProvider('targets')]
    public function testTheCauseChainIsRead32LinksDeep(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        return array_map(static function (int $at): string {
            $error = null;
            for ($link = 40; $link >= 1; $link--) {
                $error = $link === $at ? new StoreFailure(FailureKind::Transient, 'refused', '', $error) : new RuntimeException('link ' . $link, 0, $error);
            }
            return Failure::classify($error)->value;
        }, [32, 33]);
        PHP);
        self::assertSame(['transient', 'fatal'], $got);
    }

    // blueprint-test: R6-6.refused-commit-counts-on-instance
    #[DataProvider('targets')]
    public function testARefusedCommitCountsOnTheInstance(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $only = static fn (array $validator) => Kit\database()->command(['collMod' => 'pm_loan_watch', 'validator' => $validator === [] ? (object) [] : $validator]);
        base();
        $only(['position' => ['$ne' => 2]]);
        handle(engine(), event(RENEWED, 2));
        $event = [record(), array_column(inbox(), '_id')];
        $only([]);
        records()->deleteMany([]);
        base(['_id' => 't1', 'state' => ['id' => 't1'], 'timers' => ['remind' => DUE]]);
        base(['_id' => 't2', 'state' => ['id' => 't2'], 'timers' => ['remind' => DUE]]);
        $only(['$or' => [['_id' => ['$ne' => 't1']], ['timers.remind' => ['$exists' => true]]]]);
        $engine = engine();
        for ($n = 0; $n < 4; $n++) {
            tick($engine);
        }
        return [$event, record('t1'), noted()];
        PHP);
        [[$doc, $inbox], $t1, $sent] = $got;
        self::assertSame([1, 3, 'event:2', 3, '2', ['l1:2']], [$doc['position'], $doc['stepFailures'], $doc['failingStep'], $doc['halted']['attempts'], $doc['halted']['event']['id'], $inbox]);
        self::assertSame([3, 'timer:remind', 'a1'], [$t1['halted']['attempts'], $t1['halted']['event']['type'], $t1['timers']['remind']['armingId']]);
        self::assertSame(['sent loan-watch:t2:a1:0'], $sent);
    }

    // blueprint-test: R6-6.refused-count-goes-to-the-subscription
    #[DataProvider('targets')]
    public function testARefusedCountGoesToTheSubscription(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        instances()->setup();
        Kit\database()->command(['collMod' => 'pm_loan_watch', 'validator' => ['_id' => ['$ne' => 'l1']]]);
        try {
            handle(engine(), event(OPENED, 1));
            $kind = 'no failure';
        } catch (Throwable $e) {
            $kind = Failure::classify($e)->value;
        }
        return [$kind, record()];
        PHP);
        self::assertSame(['fatal', null], $got);
    }

    // blueprint-test: P0006-4.replayed-feed-changes-nothing
    #[DataProvider('targets')]
    public function testAReplayedFeedChangesNothing(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $engine = engine();
        $feed = static function () use ($engine): void {
            foreach ([event(OPENED, 1), event(OVERDUE, 2), event(RETURNED, 3)] as $e) {
                handle($engine, $e);
            }
            dispatch($engine);
        };
        $feed();
        $before = record();
        $sent = noted();
        $feed();
        return [$before, record(), $sent, noted()];
        PHP);
        self::assertTrue($got[0]['retired']);
        self::assertSame($got[0], $got[1]);
        self::assertNotSame([], $got[2]);
        self::assertSame($got[2], $got[3]);
    }

    // blueprint-test: S3-process.send-and-step-counts-are-apart
    #[DataProvider('targets')]
    public function testTheCountsOfSendsAndStepsAreApart(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE], 'failures' => 2]);
        $runs = 0;
        $engine = engine(static fn () => throw new RuntimeException('real'), static function () use (&$runs): void {
            if (++$runs <= 2) {
                throw new RuntimeException('twice');
            }
        });
        handle($engine, event(RENEWED, 2));
        $between = record();
        dispatch($engine);
        return [[$between['halted'], $between['failures'], $between['position']], [record()['halted']['command']['id'], record()['halted']['attempts']]];
        PHP);
        self::assertSame([[null, 2, 2], ['loan-watch:l1:1:0', 3]], $got);
    }

    // blueprint-test: R6-6.unreadable-error-has-the-fixed-text
    #[DataProvider('targets')]
    public function testAnErrorNobodyCanReadHasTheFixedText(string $target): void
    {
        $got = self::process($target, self::UNREADABLE . <<<'PHP'
        feed3();
        $pid = subscribe(static fn () => throw $unreadable(), ['speed' => 10]);
        $seen = [untilState('halted')];
        stop($pid);
        base();
        handle(engine(null, static fn () => throw $unreadable()), event(RENEWED, 2));
        $seen[] = record()['halted'];
        base(['outbox' => [CHARGE]]);
        $engine = engine(static fn () => throw $unreadable());
        while (dispatch($engine) !== null) {
        }
        $seen[] = record()['halted'];
        return array_map(static fn (array $halt): array => [$halt['attempts'], $halt['error']], $seen);
        PHP);
        self::assertSame(array_fill(0, 3, [3, 'unreadable error']), $got);
    }

    // blueprint-test: R6-7.unreadable-cause-is-fatal
    #[DataProvider('targets')]
    public function testAnUnreadableCauseIsFatal(string $target): void
    {
        $got = self::process($target, self::UNREADABLE . <<<'PHP'
        [$kind, $text] = Failure::reading(new RuntimeException('around it', 0, StoreFailure::unreachable('refused', '', $unreadable())));
        return [$kind->value, $text];
        PHP);
        self::assertSame(['fatal', 'unreadable error'], $got);
    }

    // blueprint-test: R6-6.unreadable-record-holds-up-nobody
    #[DataProvider('targets')]
    public function testARecordNoStepCanReadHoldsUpNobody(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['_id' => 'bad', 'timers' => ['remind' => null], 'nextDue' => 'x'], ['nextDue']);
        base(['_id' => 'owes', 'outbox' => [CHARGE]]);
        base(['timers' => ['remind' => DUE]]);
        $pid = startEngine(static fn (string $command, array $data, string $id) => note($id));
        until(static fn (): bool => count(noted()) === 2 && (record('bad')['halted'] ?? null) !== null);
        stop($pid);
        $sent = noted();
        sort($sent);
        return [$sent, array_map(static fn (array $h): array => [$h['instance'], $h['attempts']], instances()->haltedInstances())];
        PHP);
        self::assertSame([['loan-watch:l1:1:0', 'loan-watch:l1:a1:0'], [['bad', 3]]], $got);
    }

    // blueprint-test: S3-process.ticks-do-not-overlap
    #[DataProvider('targets')]
    public function testTicksDoNotOverlap(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        foreach (['l1', 'l2', 'l3'] as $id) {
            base(['_id' => $id, 'state' => ['id' => $id], 'timers' => ['remind' => DUE]]);
        }
        // a tick looks for owed commands first and for parked events last; here it takes three intervals
        before('find', 'pm_loan_watch', static function (int $nth, object $find): void {
            if (isset($find->filter->{'outbox.0'})) {
                note('begin');
                usleep(750_000);
            } elseif (($find->filter->parked ?? null) === true) {
                note('end');
            }
        }, 0);
        $pid = startEngine(static fn (string $command, array $data, string $id) => note($id));
        until(static fn (): bool => count(array_keys(noted(), 'end', true)) >= 4);
        stop($pid);
        $ticks = array_values(array_filter(noted(), static fn (string $l): bool => in_array($l, ['begin', 'end'], true)));
        $sent = array_values(array_diff(noted(), ['begin', 'end']));
        sort($sent);
        return [array_slice($ticks, 0, 8), $sent];
        PHP);
        self::assertSame(array_merge(...array_fill(0, 4, ['begin', 'end'])), $got[0]);
        self::assertSame(['loan-watch:l1:a1:0', 'loan-watch:l2:a1:0', 'loan-watch:l3:a1:0'], $got[1]);
    }

    // blueprint-test: S3-process.instances-step-side-by-side
    #[DataProvider('targets')]
    public function testInstancesStepSideBySide(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['_id' => 'l0', 'state' => ['id' => 'l0'], 'outbox' => [CHARGE]]);
        $pid = startEngine(static function (string $command, array $data, string $id): void {
            if ($id === CHARGE['id']) {
                note('hangs');
                until(static fn (): bool => in_array('go on', noted(), true), 60_000);
            }
            note($id);
        });
        until(static fn (): bool => noted() !== []);
        base(['_id' => 'l2', 'state' => ['id' => 'l2'], 'position' => 0, 'timers' => ['overdue' => ['armingId' => 'a2'] + DUE]]);
        if (!Kit\onPostgres()) {
            append('/filler/1', 'test.it.filler');
        }
        append('/loan/l2', HELD[0], ['id' => 'l2', 'heldFor' => 'r2']);
        until(static fn (): bool => in_array('loan-watch:l2:a2:0', noted(), true) && record('l2')['state']['heldFor'] === 'r2');
        $position = until(static fn (): ?int => (status(Kit\PM)['position'] ?? 0) >= 1 ? status(Kit\PM)['position'] : null);
        $while = noted();
        note('go on');
        until(static fn (): bool => in_array(CHARGE['id'], noted(), true));
        stop($pid);
        return [$while, $position];
        PHP);
        self::assertSame([['hangs', 'loan-watch:l2:a2:0'], 1], $got);
    }

    // blueprint-test: S3-process.resend-waits-its-delay
    #[DataProvider('targets')]
    public function testASendThatLostARaceWaitsItsDelay(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE]]);
        $pid = startEngine(static function (): void {
            note((string) round(microtime(true) * 1000));
            throw new App\Shared\ConcurrencyViolation('/fine/f1');
        });
        until(static fn (): bool => count(noted()) === 5);
        stop($pid);
        $at = array_map(intval(...), noted());
        return [array_map(static fn (int $a, int $b): int => $b - $a, array_slice($at, 0, 4), array_slice($at, 1, 4)), array_key_exists('failures', record())];
        PHP);
        foreach ([500, 1000, 2000, 4000] as $n => $pause) {
            self::assertGreaterThanOrEqual($pause, $got[0][$n]);
        }
        self::assertFalse($got[1]);
    }

    // blueprint-test: R8-4.far-timer-does-not-spin
    #[DataProvider('targets')]
    public function testAFarTimerDoesNotKeepTheEngineBusy(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $reads = static function (): int {
            $count = static fn (): int => Kit\database()->command(['collStats' => 'pm_loan_watch'])->toArray() !== [] ? (int) Kit\records('system.profile')->countDocuments(['ns' => getenv('MONGO_DB') . '.pm_loan_watch', 'op' => 'query', 'appName' => 'worker']) : 0;
            $before = $count();
            $pid = startEngine(static fn () => null);
            usleep(3_000_000);
            stop($pid);
            return $count() - $before;
        };
        instances()->setup();
        Kit\database()->command(['profile' => 2]);
        $without = $reads();
        $due = gmdate('Y-m-d\TH:i:s.000\Z', time() + 30 * 86400);
        base(['timers' => ['remind' => ['armingId' => 'a', 'due' => $due]]]);
        return [$without, $reads()];
        PHP);
        self::assertGreaterThan(10, $got[0]);
        self::assertLessThan(5 * $got[0], $got[1]);
    }

    // blueprint-test: P0006-6.sent-command-is-not-repeated-after-a-crash
    #[DataProvider('targets')]
    public function testASentCommandIsNotRepeatedAfterACrash(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::PROCESS . <<<'PHP'
            Kit\store()->setup();
            $fine = App\Shared\EventStore\Write::mintedId(CHARGE['id']);
            Kit\store()->append('/fine/' . $fine, [new App\Shared\EventStore\DomainEvent('library.fine.fine-charged', ['id' => $fine, 'loanId' => 'l1', 'readerId' => 'r1', 'amount' => 200])], 'c', causation: CHARGE['id']);
            // a command that its own event does not forbid: only the stored cause tells that it was sent
            [$opened, $renewed] = [OPENED[1] + ['id' => 'l1'], RENEWED[1] + ['id' => 'l1']];
            Kit\store()->append('/loan/l1', [new App\Shared\EventStore\DomainEvent(OPENED[0], $opened)], 'c');
            Kit\store()->append('/loan/l1', [new App\Shared\EventStore\DomainEvent(RENEWED[0], $renewed)], 'c', causation: 'loan-watch:l1:1:1');
            base(['outbox' => [CHARGE, ['id' => 'loan-watch:l1:1:1', 'command' => 'renew-loan', 'type' => 'library.loan.renew-loan', 'data' => $renewed]]]);
            PHP);
            $worker = $app->worker();
            try {
                $got = $app->ask(self::PROCESS . <<<'PHP'
                until(static fn (): bool => record()['outbox'] === []);
                usleep(500_000);
                $types = array_count_values(array_column(Kit\store()->after(-1, 100), 'type'));
                return [$types['library.fine.fine-charged'], $types['library.loan.loan-renewed'], array_key_exists('failures', record()), record()['halted']];
                PHP);
            } finally {
                $worker->stop();
            }
            self::assertSame([1, 1, false, null], $got, $worker->log());
        });
    }
}
