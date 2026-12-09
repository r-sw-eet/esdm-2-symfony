<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** A halt and its repair concern one event, and a cursor knows the event store it comes from. */
final class CursorTest extends LiveTestCase
{
    private const OTHER_STORE = 'the event store is not the one this read store has read';

    // blueprint-test: R11-2.skip-loses-no-older-event
    #[DataProvider('targets')]
    public function testASkipLosesNoOlderEvent(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            note('run ' . $e->id);
            if ($e->id === '1' && !in_array('back', noted(), true)) {
                throw StoreFailure::unreachable('away');
            }
            if ($e->id === '2') {
                throw new RuntimeException('real');
            }
        });
        $halted = untilState('halted');
        $count = static fn (string $line): int => count(array_keys(noted(), $line, true));
        $tries = $count('run 1');
        usleep(3_700_000);
        $seen = [$halted['event_id'], $count('run 1') - $tries];
        Registry::skip(stored(), SUBSCRIPTION, '2');
        $seen = [...$seen, status()['position'] === $halted['position'], status()['skipped'] ?? null, status()['state']];
        note('back');
        $end = untilState('running', 3);
        stop($pid);
        return [...$seen, $count('run 2'), $count('run 3') > 0, $end['skipped']];
        PHP);
        self::assertSame(['2', 0, true, ['2'], 'running', 3, true, []], $got);
    }

    // blueprint-test: R11-2.skipped-event-survives-a-restart
    #[DataProvider('targets')]
    public function testASkippedEventIsPassedOverAfterARestart(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        stored()->write(SUBSCRIPTION, ['skipped' => ['2']]);
        $pid = subscribe(static fn (StoredEvent $e) => note('run ' . $e->id), ['speed' => 10, 'check' => static function (array $raw): StoredEvent {
            return (string) $raw['id'] === '2' ? throw new RuntimeException('no event') : StoredEvent::fromArray($raw);
        }]);
        $end = untilState('running', 3);
        stop($pid);
        $handled = noted();
        sort($handled);
        return [$handled, $end['skipped'], $end['attempts']];
        PHP);
        self::assertSame([['run 1', 'run 3'], [], 0], $got);
    }

    // blueprint-test: R11-2.halt-behind-the-cursor-of-another-worker
    #[DataProvider('targets')]
    public function testAHaltBehindTheCursorOfAnotherWorkerIsNone(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '1') {
                if (nth('run 1') === 3) {
                    stored()->write(SUBSCRIPTION, ['position' => 1]);
                }
                throw new RuntimeException('real');
            }
            note('run ' . $e->id);
        }, ['speed' => 10, 'key' => static fn (): string => 'one']);
        $end = untilState('running', 3);
        stop($pid);
        return [noted(), preg_grep('/^CRITICAL/', logged()), count(preg_grep('/^WARNING .*cursor is past/', logged())), $end['failures'] ?? []];
        PHP);
        self::assertSame([['run 1', 'run 1', 'run 1', 'run 2', 'run 3'], [], 1, []], $got);
    }

    // blueprint-test: R11-2.halt-without-a-record-is-not-lost
    #[DataProvider('targets')]
    public function testAHaltWithoutARecordEndsTheFeed(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            if ($e->id === '2') {
                if (nth('run 2') === 3) {
                    rows('subscriptions')->deleteOne(['_id' => SUBSCRIPTION]);
                }
                throw new RuntimeException('real');
            }
        }, ['speed' => 10]);
        $code = until(static fn (): ?int => pcntl_waitpid($pid, $status, WNOHANG) === $pid ? pcntl_wexitstatus($status) : null, 10_000);
        return [$code !== 0, count(array_keys(noted(), 'run 2', true))];
        PHP);
        self::assertSame([true, 3], $got);
    }

    // blueprint-test: R11-4.event-store-of-another-moment-ends-the-boot
    #[DataProvider('targets')]
    public function testAnEventStoreOfAnotherMomentEndsTheBoot(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::KIT . <<<'PHP'
            boot();
            started();
            foreach (['r1', 'r2', 'r3'] as $id) {
                append('/reader/' . $id, 'library.reader.reader-registered', ['id' => $id, 'name' => $id]);
            }
            PHP);
            foreach ([['position' => 99], ['position' => 2, 'last' => ['id' => '2', 'hash' => str_repeat('f', 64)]]] as $cursor) {
                $app->ask(self::KIT . 'stored()->write("readers_1", $input);', $cursor);
                $worker = $app->worker();
                for ($end = microtime(true) + 30; $worker->running() && microtime(true) < $end; usleep(50_000)) {
                }
                $ended = !$worker->running();
                $code = $worker->stop();
                self::assertSame([true, 78], [$ended, $code], $worker->log());
                self::assertStringContainsString(self::OTHER_STORE, $worker->log());
            }
        });
    }

    // blueprint-test: R11-4.cursor-of-an-older-release-goes-on
    #[DataProvider('targets')]
    public function testACursorOfAnOlderReleaseGoesOn(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        feed3();
        $hashes = array_column(Kit\raw(), 'hash', 'id');
        stored()->ensure(['bare_1' => 'beginning', 'late_1' => 'beginning'], static fn (): ?int => null);
        stored()->write('bare_1', ['position' => 2]);
        stored()->write('late_1', ['position' => 2, 'last' => ['id' => '1', 'hash' => $hashes[1]]]);
        $wrong = App\Shared\Subscription\Feed::compare(store(), stored()->all(['bare_1', 'late_1']));
        $seen = [];
        foreach (['bare_1', 'late_1'] as $id) {
            $pid = subscribe(static fn (StoredEvent $e) => note($id . ' ' . $e->id), ['id' => $id]);
            until(static fn (): bool => stored()->load($id) === 3);
            stop($pid);
            $seen[] = status($id)['last'] == ['id' => '3', 'hash' => $hashes[3]];
        }
        return [$wrong, $seen, noted()];
        PHP);
        self::assertSame([[], [true, true], ['bare_1 3', 'late_1 3']], $got);
    }

    // blueprint-test: R12-3.worker-beside-a-busy-one-boots
    #[DataProvider('targets')]
    public function testAWorkerBesideABusyOneBoots(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        feed3();
        started();
        $cursor = static fn (int $id, string $hash): array => ['readers_1' => ['position' => $id, 'last' => ['id' => (string) $id, 'hash' => $hash]]];
        stored()->save($cursor(store()->head(), array_column(Kit\raw(), 'hash', 'id')[store()->head()]));
        ['checks' => $checks] = together([
            'busy' => static function () use ($cursor): void {
                while (!in_array('checked', noted(), true)) {
                    append('/row/1');
                    $head = store()->newest();
                    stored()->save($cursor($head, store()->hashes([(string) $head])[(string) $head]));
                    nth('moved');
                }
            },
            'checks' => static function (): array {
                until(static fn (): bool => count(noted()) > 5);
                $before = stored()->load('readers_1');
                // the other one saves two more events right before each read of the cursors
                before('find', 'subscriptions', static function (int $n, object $sent): void {
                    if (isset($sent->filter->_id->{'$in'})) {
                        $moves = count(noted());
                        usleep(10_000);
                        until(static fn (): bool => count(noted()) >= $moves + 2);
                    }
                }, 0);
                $failed = [];
                for ($i = 0; $i < 300; $i++) {
                    try {
                        started();
                    } catch (Throwable $e) {
                        $failed[] = $e->getMessage();
                    }
                }
                $after = stored()->load('readers_1');
                $busy = until(static fn (): bool => stored()->load('readers_1') > $after);
                note('checked');
                return [$failed, $after > $before, $busy];
            },
        ]);
        return $checks;
        PHP);
        self::assertSame([[], true, true], $got);
    }

    // blueprint-test: R11-4.restore-under-a-running-worker-halts
    #[DataProvider('targets')]
    public function testARestoreUnderARunningWorkerHalts(string $target): void
    {
        $other = $target === App::ESDB ? Stores::fresh($target) : null;
        try {
            $got = self::inApp($target, <<<'PHP'
            feed3();
            $name = Kit\onPostgres() ? 'DATABASE_URL' : 'ESDB_URL';
            $proxy = new Proxy(getenv($name));
            env($name, $proxy->url);
            $pid = subscribe(static fn () => null, ['speed' => 5]);
            untilState('running', 3);
            if ($input === null) {
                change('DELETE FROM eventstore WHERE id IN (2, 3)');
            } else {
                $proxy->aim($input);
            }
            $proxy->cut();
            $status = untilState('halted', 3);
            stop($pid);
            return [$status['attempts'], $status['event_id'], $status['event_type'], $status['error']];
            PHP, $other?->env['ESDB_URL']);
        } finally {
            $other?->drop();
        }
        self::assertSame([3, '3', 'read-after'], array_slice($got, 0, 3));
        self::assertStringContainsString(self::OTHER_STORE, $got[3]);
    }
}
