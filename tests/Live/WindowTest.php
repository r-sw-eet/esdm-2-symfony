<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** What a feed takes in, what it keeps, and how it and its worker end. */
final class WindowTest extends LiveTestCase
{
    private const WORKER = <<<'PHP'
    $worker = static function (string $name): mixed {
        return proc_open(['php', 'bin/console', 'app:worker', '--no-debug'], [1 => ['file', Kit\notes() . '.' . $name, 'w'], 2 => ['redirect', 1]], $pipes, Kit\kernel()->getProjectDir(), ['OPS_HEARTBEAT' => Kit\notes() . '.alive-' . $name] + getenv());
    };
    $end = static function (mixed $process): array {
        $from = microtime(true);
        proc_terminate($process);
        $code = until(static fn (): ?int => ($s = proc_get_status($process))['running'] ? null : $s['exitcode'], 15_000);

        return [$code, microtime(true) - $from];
    };

    PHP;

    // blueprint-test: R11-6.memory-does-not-grow-with-the-events
    #[Group('full')]
    #[DataProvider('targets')]
    public function testTheMemoryDoesNotGrowWithTheEvents(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        prepare();
        $text = str_repeat('x', 8000);
        $fill = static function (int $count) use ($text): void {
            for ($n = 0; $n < $count; $n += 100) {
                store()->append('/row/' . $n, array_map(static fn (): App\Shared\EventStore\DomainEvent => new App\Shared\EventStore\DomainEvent('test.row.a', ['text' => $text]), range(1, 100)), 'c');
            }
        };
        $pid = subscribe(static fn () => null, ['check' => static function (array $raw): StoredEvent {
            static $n = 0;
            if (in_array(++$n, [1000, 5000], true)) {
                gc_collect_cycles();
                note((string) memory_get_usage());
            }
            return StoredEvent::fromArray($raw);
        }]);
        // the memory of the processes beside the runner: the 16 that handle events and the feed
        $beside = static function () use ($pid): int {
            $kb = 0;
            foreach (explode(' ', trim((string) file_get_contents("/proc/$pid/task/$pid/children"))) as $child) {
                preg_match('/^RssAnon:\s+(\d+)/m', (string) file_get_contents("/proc/$child/status"), $rss);
                $kb = max($kb, (int) $rss[1]);
            }
            return $kb * 1024;
        };
        $seen = [];
        foreach ([1000, 4000] as $count) {
            $fill($count);
            untilState('running', store()->head());
            $seen[] = $beside();
        }
        stop($pid);
        return [(int) noted()[1] - (int) noted()[0], $seen[1] - $seen[0]];
        PHP);
        self::assertLessThan(8_000_000, $got[0]);
        self::assertLessThan(8_000_000, $got[1]);
    }

    // blueprint-test: R11-10.stream-that-opens-and-fails-goes-on-counting
    public function testAStreamThatOpensAndFailsGoesOnCounting(): void
    {
        $got = self::inApp(App::ESDB, <<<'PHP'
        env('ESDB_URL', standIn(static function (Wire $wire, array $asked): void {
            if ($asked['path'] !== '/api/v2/data/observe-events') {
                $wire->send(200, END);
                return;
            }
            $wire->open();
            $wire->line(['type' => 'heartbeat', 'data' => new stdClass()]);
            usleep(20_000);
            $wire->reset();
        }));
        stored()->ensure([SUBSCRIPTION => 'beginning'], static fn (): ?int => null);
        $pid = subscribe(static fn () => null, ['speed' => 20]);
        untilState('retrying');
        $seen = [];
        $pauses = until(static function () use (&$seen): ?array {
            $status = status();
            $seen[json_encode([$status['state'], $status['attempts'], $status['since']])] = true;
            preg_match_all('/in (\d+)ms/', implode("\n", logged()), $found);
            return count($found[1]) >= 8 ? array_slice($found[1], 0, 8) : null;
        }, 60_000);
        stop($pid);
        return [array_map(intval(...), $pauses), array_map(static fn (string $s): array => array_slice(json_decode($s), 0, 2), array_keys($seen))];
        PHP);
        self::assertSame([[500, 1000, 2000, 4000, 8000, 16000, 30000, 30000], [['retrying', 0]]], $got);
    }

    // blueprint-test: R11-12.stopped-worker-sends-nothing-twice
    #[DataProvider('targets')]
    public function testAStoppedWorkerSendsNothingTwice(string $target): void
    {
        $got = self::inApp($target, self::WORKER . <<<'PHP'
        boot();
        started();
        env('POSTBOX_API_KEY', 'k');
        env('POSTBOX_BASE_URL', standIn(static function (Wire $wire): void {
            usleep(1_500_000);
            $wire->send(201, '{}');
        }));
        $first = $worker('first');
        foreach (['a', 'b', 'c'] as $id) {
            post('/listing/list-company', ['id' => $id, 'name' => 'Firma', 'email' => $id . '@example.org']);
        }
        until(static fn (): bool => count(asked()) === 3);
        [$code, $seconds] = $end($first);
        $second = $worker('second');
        sleep(6);
        $end($second);
        return [$code, $seconds < 8, count(asked())];
        PHP, example: '0010-external-systems');
        self::assertSame([0, true, 3], $got);
    }

    // blueprint-test: R11-14.two-workers-take-effect-once
    #[Group('full')]
    #[DataProvider('targets')]
    public function testTwoWorkersTakeEffectOnce(string $target): void
    {
        $path = 'src/Shared/Process/Instances.php';
        // a sent command stays in the outbox for two ticks, so the other worker sends it as well
        $slow = preg_replace('/function sent\([^\n]*\): void\n    \{\n/', "$0        usleep(2000 * Engine::TICK_MS);\n", App::files('library', $target)[$path], -1, $count);
        self::assertSame(1, $count);
        $got = self::inApp($target, self::WORKER . <<<'PHP'
        boot();
        started();
        env('MAILER_API_KEY', 'k');
        env('MAILER_BASE_URL', standIn(static fn (Wire $wire) => $wire->send(200, '{}')));
        $workers = [$worker('one'), $worker('two')];
        for ($n = 0; $n < 40; $n++) {
            post('/circulation/open-loan', ['copyId' => 'c' . $n, 'readerId' => 'r' . $n, 'email' => 'a@b.example', 'title' => 'T', 'remindAt' => '2020-01-01T00:00:00.000Z', 'dueAt' => '2020-02-01T00:00:00.000Z']);
        }
        until(static fn (): bool => count(events('library.fine.fine-charged')) >= 40, 120_000);
        until(static fn (): bool => stored()->load('handler_send_loan_reminder_1') >= max(array_column(events('library.loan.borrower-reminded'), 'id')), 30_000);
        usleep(1_000_000);
        $seen = array_map(static fn (string $type): int => count(events('library.' . $type)), ['loan.borrower-reminded', 'loan.loan-overdue', 'fine.fine-charged']);
        $halted = rows('subscriptions')->countDocuments(['state' => 'halted']) + rows('pm_loan_watch')->countDocuments(['halted' => ['$nin' => [null, false]]]);
        array_map($end, $workers);
        $keys = array_map(static fn (array $a): string => $a['headers']['idempotency-key'], asked());
        $took = static function (string $name): array {
            preg_match_all('/(loan-watch:\S+) (?:accepted|rejected)/', (string) file_get_contents(Kit\notes() . '.' . $name), $m);
            return array_unique($m[1]);
        };
        return [$seen, $halted, count(array_unique($keys)), count($keys) <= 80, count(array_intersect($took('one'), $took('two'))) >= 10];
        PHP, files: [$path => $slow]);
        self::assertSame([[40, 40, 40], 0, 40, true, true], $got);
    }

    // blueprint-test: R11-15.one-blocked-key-does-not-stop-the-feed
    #[DataProvider('targets')]
    public function testOneBlockedKeyDoesNotStopTheFeed(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        prepare();
        for ($n = 0; $n < 40; $n++) {
            append('/row/first');
        }
        for ($n = 0; $n < 30; $n++) {
            append('/row/' . $n);
        }
        $pid = subscribe(static function (StoredEvent $e): void {
            note('begin');
            $first = $e->subject === '/row/first';
            $first ? until(static fn (): bool => in_array('release', noted(), true), 60_000) : usleep(50_000);
            note($first ? 'first' : 'other');
        });
        $count = static fn (string $line): int => count(array_keys(noted(), $line, true));
        until(static fn (): bool => $count('other') === 30);
        $seen = [$count('first')];
        note('release');
        until(static fn (): bool => $count('first') === 40);
        stop($pid);
        [$now, $most] = [0, 0];
        foreach (noted() as $line) {
            $now += ['begin' => 1, 'release' => 0][$line] ?? -1;
            $most = max($most, $now);
        }
        return [...$seen, $count('first'), $most <= 16, $most > 1];
        PHP);
        self::assertSame([0, 40, true, true], $got);
    }

    // blueprint-test: R11-16.window-ends-at-its-size
    #[DataProvider('targets')]
    public function testTheWindowEndsAtItsSize(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        ini_set('memory_limit', '-1');
        $mib = 1_048_576;
        $cases = [['test.row.a', array_fill(0, 80, $mib)], ['test.row.b', [65 * $mib, 0, 0, 0]]];
        if (Kit\onPostgres()) {
            prepare();
        }
        $seen = [];
        foreach ($cases as [$type, $sizes]) {
            $id = strtr($type, '.', '_') . '_1';
            stored()->ensure([$id => 'beginning'], static fn (): ?int => null);
            if (Kit\onPostgres()) {
                $first = max(0, store()->head()) + 1;
                foreach ($sizes as $n => $size) {
                    append('/row/' . $type . $n, $type, ['text' => str_repeat('x', $size)]);
                }
            } else {
                $first = 1;
                env('ESDB_URL', standIn(static function (Wire $wire, array $asked) use ($type, $sizes): void {
                    $after = (int) (json_decode($asked['body'], true)['options']['lowerBound']['id'] ?? 0);
                    if ($asked['path'] !== '/api/v2/data/observe-events') {
                        $wire->send(200, END);
                        return;
                    }
                    $wire->open();
                    foreach ($sizes as $n => $size) {
                        if ($n + 1 > $after) {
                            $wire->line(['type' => 'event', 'data' => ['specversion' => '1.0', 'id' => (string) ($n + 1), 'source' => 'https://it', 'subject' => '/row/' . $n, 'type' => $type, 'time' => '2026-01-01T00:00:00.000000000Z', 'datacontenttype' => 'application/json', 'data' => ['payload' => ['text' => str_repeat('x', $size)]], 'hash' => str_repeat('0', 64), 'predecessorhash' => str_repeat('0', 64)]]);
                        }
                    }
                    while (true) {
                        sleep(1);
                        $wire->line(['type' => 'heartbeat', 'data' => new stdClass()]);
                    }
                }));
            }
            $pid = subscribe(static function (StoredEvent $e) use ($first, $type): void {
                if ((int) $e->id === $first) {
                    note($type . ' open');
                    until(static fn (): bool => in_array($type . ' release', noted(), true), 100_000);
                    return;
                }
                note($type);
            }, ['id' => $id, 'types' => [$type]]);
            $behind = static fn (): int => count(array_keys(noted(), $type, true));
            until(static fn (): bool => in_array($type . ' open', noted(), true) && $behind() >= ($type === 'test.row.a' ? 63 : 0), 60_000);
            sleep(2);
            $seen[] = $behind();
            note($type . ' release');
            until(static fn (): bool => $behind() === count($sizes) - 1, 60_000);
            stop($pid);
        }
        return $seen;
        PHP);
        self::assertSame([63, 0], $got);
    }
}
