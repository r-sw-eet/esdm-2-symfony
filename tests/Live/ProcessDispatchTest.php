<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The commands an instance owes, and the tick that finds them and the due timers (1002 sections 2, 6 and 12). */
final class ProcessDispatchTest extends ProcessTestCase
{
    private const NEXT = "['id' => 'loan-watch:l1:1:1'] + CHARGE";

    // blueprint-test: P1002-2.third-failed-send-halts-the-instance
    #[DataProvider('targets')]
    public function testTheThirdFailedSendHaltsTheInstanceAlone(string $target): void
    {
        $next = self::NEXT;
        [$doc, $sent, $critical] = self::process($target, <<<PHP
        base(['outbox' => [CHARGE, {$next}]]);
        base(['_id' => 'l2', 'outbox' => [['id' => 'loan-watch:l2:1:0'] + CHARGE]]);
        PHP . <<<'PHP'

        $pid = startEngine(static function (string $command, array $data, string $id): void {
            if (nth($id) !== 2 && $id === CHARGE['id']) {
                throw new RuntimeException('real');
            }
            if ($id === CHARGE['id']) {
                throw StoreFailure::unreachable('outage');
            }
        }, null, 10);
        until(static fn (): bool => (record()['halted'] ?? null) !== null && record('l2')['outbox'] === []);
        usleep(300_000);
        stop($pid);
        return [record(), array_count_values(noted()), count(array_filter(logged(), static fn (string $l): bool => str_starts_with($l, 'CRITICAL')))];
        PHP);
        self::assertEquals(['loan-watch:l1:1:0' => 4, 'loan-watch:l2:1:0' => 1], $sent);
        self::assertSame([3, 3, 'loan-watch:l1:1:0', ['loan-watch:l1:1:0', 'loan-watch:l1:1:1'], 1], [$doc['failures'], $doc['halted']['attempts'], $doc['halted']['command']['id'], array_column($doc['outbox'], 'id'), $critical]);
    }

    // blueprint-test: P1002-6.wrong-command-counts
    #[DataProvider('targets')]
    public function testACommandThatIsWrongCounts(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $answers = [
            static fn () => throw new App\Shared\InvalidId(),
        ];
        $send = static fn (Closure $answer): Closure => static function (string $command, array $data, string $id) use ($answer): void {
            note($id);
            $answer();
        };
        // the real route refuses a fine without its fields
        $real = static function (string $command, array $data, string $id): void {
            note($id);
            Kit\commands()->route('library.fine.' . $command, App\Shared\Http\Payload::of(['amount' => 'x']), $id, $id);
        };
        $got = [];
        foreach ([...array_map($send, $answers), $real] as $n => $run) {
            base(['_id' => 'r' . $n, 'outbox' => [['id' => 'run' . $n] + CHARGE]]);
            $engine = engine($run);
            while (dispatch($engine, 'r' . $n) !== null) {
            }
            dispatch($engine, 'r' . $n);
            $doc = record('r' . $n);
            $got[] = [count(array_keys(noted(), 'run' . $n, true)), $doc['halted']['command']['id'], $doc['halted']['attempts'], count($doc['outbox']), $doc['halted']['error']];
        }
        return $got;
        PHP);
        foreach (['InvalidId', 'InvalidInput'] as $n => $name) {
            self::assertSame([3, 'run' . $n, 3, 1], array_slice($got[$n], 0, 4), $name);
            self::assertStringContainsString($name, $got[$n][4]);
        }
    }

    // blueprint-test: R10-4.taken-subject-is-final-for-a-process-manager
    #[DataProvider('targets')]
    public function testACreateOnASubjectOfSomebodyElseIsRefusedOnce(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE]]);
        $engine = engine(static function (string $command, array $data, string $id): void {
            note($id);
            throw new App\Shared\SubjectNotPristine('/fine/f1');
        });
        for ($n = 0; $n < 3; $n++) {
            dispatch($engine);
        }
        $doc = record();
        return [count(noted()), array_map(static fn (string $l): string => strtok($l, ' '), logged()), $doc['outbox'], $doc['halted'] ?? null, $doc['failures'] ?? 0];
        PHP);
        self::assertSame([1, ['WARNING'], [], null, 0], $got);
    }

    // blueprint-test: P1002-6.lost-race-of-a-reaction-is-retried
    #[DataProvider('targets')]
    public function testALostRaceOfACommandIsRetried(string $target): void
    {
        [$doc, $sends] = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE]]);
        $pid = startEngine(static function (string $command, array $data, string $id): void {
            $n = nth($id);
            if ($n <= 5) {
                throw App\Shared\ConcurrencyViolation::lostRaces('charge-fine', '/fine/f1', 3);
            }
            if ($n === 6) {
                throw new App\Shared\InvariantViolation('charge-fine', 'b', null);
            }
        }, null, 50);
        until(static fn (): bool => record()['outbox'] === []);
        usleep(300_000);
        stop($pid);
        return [record(), count(noted())];
        PHP);
        self::assertSame([7, null], [$sends, $doc['halted']]);
        self::assertArrayNotHasKey('failures', $doc);
    }

    // blueprint-test: P1002-6.waiting-command-holds-back-the-next
    #[DataProvider('targets')]
    public function testACommandThatWaitsHoldsBackTheNext(string $target): void
    {
        $next = self::NEXT;
        $sent = self::process($target, "base(['outbox' => [CHARGE, {$next}]]);\n" . <<<'PHP'
        $pid = startEngine(static function (string $command, array $data, string $id): void {
            if (nth($id) <= 2 && $id === CHARGE['id']) {
                throw StoreFailure::unreachable('outage');
            }
        }, null, 5);
        until(static fn (): bool => record()['outbox'] === []);
        stop($pid);
        return noted();
        PHP);
        self::assertSame(['loan-watch:l1:1:0', 'loan-watch:l1:1:0', 'loan-watch:l1:1:0', 'loan-watch:l1:1:1'], $sent);
    }

    // blueprint-test: P1002-12.send-count-survives-a-restart
    #[DataProvider('targets')]
    public function testTheCountOfSendsSurvivesARestart(string $target): void
    {
        [$doc, $sends] = self::process($target, <<<'PHP'
        base(['outbox' => [CHARGE], 'failures' => 2]);
        foreach ([1, 2] as $_) {
            $pid = startEngine(static function (string $command, array $data, string $id): void {
                note($id);
                throw new RuntimeException('real');
            }, null, 10);
            until(static fn (): bool => record()['halted'] !== null);
            usleep(700_000);
            stop($pid);
        }
        return [record(), count(noted())];
        PHP);
        self::assertSame([1, 3, 'loan-watch:l1:1:0'], [$sends, $doc['halted']['attempts'], $doc['halted']['command']['id']]);
    }

    // blueprint-test: S4.eight-instances-send-at-once
    #[DataProvider('targets')]
    public function testEightInstancesSendAtOnce(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        foreach (['loan-watch', 'other-watch'] as $name) {
            for ($n = 0; $n < 12; $n++) {
                records('pm_' . strtr($name, '-', '_'))->insertOne(['_id' => 'i' . $n, 'state' => ['id' => 'i' . $n], 'position' => 1, 'retired' => false, 'retiredAt' => null, 'timers' => (object) [], 'nextDue' => null, 'outbox' => [['id' => $name . ':i' . $n . ':1:0'] + CHARGE], 'halted' => null]);
            }
        }
        $pid = startEngine(static function (string $command, array $data, string $id): void {
            note('+ ' . $id);
            usleep(250_000);
            note('- ' . $id);
        }, null, 1, ['loan-watch', 'other-watch']);
        until(static fn (): bool => count(noted()) === 48);
        usleep(400_000);
        stop($pid);
        return noted();
        PHP);
        $now = $most = 0;
        foreach ($got as $line) {
            $now += $line[0] === '+' ? 1 : -1;
            $most = max($most, $now);
        }
        self::assertSame([8, 48, 24], [$most, count($got), count(array_unique(array_filter($got, static fn (string $l): bool => $l[0] === '+')))]);
    }

    // blueprint-test: S7.tick-loads-only-due-instances
    #[DataProvider('targets')]
    public function testATickLoadsOnlyTheDueInstance(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $late = '2099-01-01T00:00:00.000Z';
        base(['timers' => ['remind' => DUE]]);
        records()->insertMany(array_map(static fn (int $n): array => ['_id' => 'w' . $n, 'state' => ['id' => 'w' . $n], 'position' => 1, 'retired' => false, 'retiredAt' => null, 'timers' => ['remind' => ['armingId' => 'w', 'due' => $late]], 'nextDue' => $late, 'outbox' => [], 'halted' => null], range(1, 500)));
        $loaded = [];
        after('find', 'pm_loan_watch', static function (object $reply) use (&$loaded): void {
            foreach ($reply->cursor->firstBatch as $doc) {
                $loaded[] = [(string) $doc->_id, isset($doc->state)];
            }
        });
        tick(engine());
        return [$loaded, noted(), Kit\database()->selectCollection('pm_loan_watch')->countDocuments(['nextDue' => $late])];
        PHP);
        self::assertSame([['sent loan-watch:l1:a1:0'], 500], [$got[1], $got[2]]);
        self::assertContains(['l1', true], $got[0]);
        // the wake asks for the next due time, which one waiting instance holds
        $others = array_unique(array_column(array_filter($got[0], static fn (array $d): bool => $d[0] !== 'l1'), 0));
        self::assertLessThanOrEqual(1, count($others));
        self::assertNotContains(true, array_column(array_filter($got[0], static fn (array $d): bool => $d[0] !== 'l1'), 1));
    }

    // blueprint-test: R7-9.waiting-instances-starve-nobody
    #[DataProvider('targets')]
    public function testInstancesThatWaitStarveNobody(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        // a resend waits from its second failure on, so each of the page has failed once when the others come
        records()->insertMany(array_map(static fn (int $n): array => ['_id' => sprintf('a%04d', $n), 'state' => ['id' => 'a'], 'position' => 1, 'retired' => false, 'retiredAt' => null, 'timers' => (object) [], 'nextDue' => null, 'outbox' => [['id' => sprintf('a%04d', $n)] + CHARGE], 'halted' => null], range(1, App\Shared\Process\Engine::TICK_PAGE)));
        $pid = startEngine(static function (string $command, array $data, string $id): void {
            note($id);
            if ($id[0] === 'a') {
                throw StoreFailure::unreachable('later');
            }
        }, null, 0.01);
        until(static fn (): bool => count(noted()) >= App\Shared\Process\Engine::TICK_PAGE, 60_000);
        base(['_id' => 'z1', 'outbox' => [['id' => 'z1'] + CHARGE]]);
        base(['_id' => 'z2', 'state' => ['id' => 'z2'], 'timers' => ['remind' => DUE]]);
        $behind = until(static fn (): ?array => count($all = array_slice(noted(), App\Shared\Process\Engine::TICK_PAGE)) >= 2 ? $all : null, 60_000);
        stop($pid, SIGKILL);
        sort($behind);
        return $behind;
        PHP);
        self::assertSame(['loan-watch:z2:a1:0', 'z1'], $got);
    }

    // blueprint-test: R8-5.failed-background-read-is-survived
    #[DataProvider('targets')]
    public function testAFailedReadOfTheNextDueTimeIsSurvived(string $target): void
    {
        $got = self::process($target, <<<'PHP'
        $pid = startEngine(static fn (string $command, array $data, string $id) => note($id));
        $at = microtime(true);
        append('/loan/l1', OPENED[0], ['id' => 'l1', 'remindAt' => gmdate('Y-m-d\TH:i:s.v\Z', (int) $at + 2)] + OPENED[1]);
        until(static fn (): bool => record() !== null);
        $failed = static fn (): int => count(array_filter(logged(), static fn (string $l): bool => str_contains($l, 'scan')));
        // the driver reads once more after a lost connection, so that one fails twice
        foreach ([['closeConnection' => true], ['errorCode' => 2]] as $n => $how) {
            failMongo(['find'], 2 - $n, $how + ['appName' => 'worker', 'namespace' => getenv('MONGO_DB') . '.pm_loan_watch']);
            until(static fn (): bool => $failed() === $n + 1);
        }
        until(static fn (): bool => noted() !== [], 8000);
        $alive = pcntl_waitpid($pid, $status, WNOHANG) === 0;
        stop($pid);
        return [$alive, count(noted()), str_starts_with(noted()[0], 'loan-watch:l1:')];
        PHP);
        self::assertSame([true, 1, true], $got);
    }
}
