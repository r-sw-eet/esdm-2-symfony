<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use Esdm\Generator\Tests\Vectors\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** loan-watch on a real MongoDB under the faults a seed draws: repeats, rivals, kills, lost answers and halts (0006 section 5). */
final class ProcessFaultTest extends LiveTestCase
{
    private const SEEDS_PER_RUN = 20;

    private const BODY = <<<'PHP'
    use App\Shared\EventStore\StoredEvent;
    use App\Shared\Subscription\StoreFailure;
    use function Kit\{before, database, dispatch, engine, handle, hooks, instances, records, tick};
    require_once dirname((new ReflectionFunction('Kit\kernel'))->getFileName()) . '/process.php';

    // the first receipt of a command id takes effect, a later one must have the same data
    $receive = static function (string $command, array $data, string $id): void {
        $sent = json_encode(['id' => $id, 'command' => $command, 'data' => $data]);
        $seen = records('effects')->findOneAndUpdate(['_id' => $id], ['$setOnInsert' => ['sent' => $sent, 'at' => hrtime(true)]], ['upsert' => true]);
        if ($seen !== null && $seen['sent'] !== $sent) {
            records('effects')->insertOne(['sent' => 'OTHER DATA ' . $sent, 'at' => hrtime(true)]);
        }
    };
    $of = static fn (string $instance): ?array => records()->findOne(['_id' => $instance]);
    $idle = static function ($engine, string $instance) use ($of): void {
        for ($n = 0; $n < 40; $n++) {
            $doc = $of($instance);
            $due = array_filter($doc['timers'] ?? [], static fn (array $t): bool => $t['due'] < '2090');
            if ($doc === null || ($doc['halted'] ?? null) !== null || ($due === [] && $doc['outbox'] === [] && !($doc['parked'] ?? false))) {
                return;
            }
            tick($engine);
        }
        throw new RuntimeException($instance . ' does not come to rest');
    };
    $forked = static function (Closure $do): int {
        $pid = Kit\fork();
        if ($pid === 0) {
            try {
                $do();
            } catch (Throwable $e) {
                fwrite(STDERR, $e . "\n");
            }
            posix_kill(posix_getpid(), SIGKILL);
        }
        return $pid;
    };
    $wait = static function (int $pid): void { pcntl_waitpid($pid, $status); };

    $runs = [];
    foreach ($input as $seed => $steps) {
        instances()->setup();
        foreach (['pm_loan_watch', 'pm_loan_watch_inbox', 'effects'] as $name) {
            records($name)->deleteMany([]);
        }
        $events = [];
        $broken = [];
        foreach ($steps as ['step' => $step, 'event' => $raw]) {
            $event = $events[$step['at']] = StoredEvent::fromArray(['subject' => '/loan/' . $step['instance']] + $raw);
            $instance = $step['instance'];
            $positions = array_column(iterator_to_array(records()->find(), false), 'position', '_id');
            $whole = static function ($engine) use ($event, $instance, $idle): void {
                handle($engine, $event);
                $idle($engine, $instance);
            };
            $failed = false;
            switch ($step['fault']) {
                case 'again':
                    handle(engine($receive), $event);
                    break;
                case 'older':
                    if ($step['at'] > 1) {
                        $older = $events[intdiv($step['at'], 2)];
                        handle(engine($receive), $older);
                    }
                    break;
                case 'rival':
                    $rivals = [$forked(static fn () => $whole(engine($receive))), $forked(static fn () => $whole(engine($receive)))];
                    array_map($wait, $rivals);
                    break;
                case 'kill':
                    $wait($forked(static function () use ($whole, $receive, $step): void {
                        $writes = 0;
                        foreach (['update', 'delete', 'insert'] as $write) {
                            foreach (['pm_loan_watch', 'pm_loan_watch_inbox'] as $name) {
                                before($write, $name, static function () use (&$writes, $step): void {
                                    if ($writes++ === $step['after']) {
                                        posix_kill(posix_getpid(), SIGKILL);
                                    }
                                }, 0);
                            }
                        }
                        $whole(engine($receive));
                    }));
                    break;
                case 'lost-send':
                case 'lost-answer':
                    $whole(engine(static function (string $command, array $data, string $id) use ($receive, $step, &$failed): void {
                        if ($failed || $step['fault'] === 'lost-answer') {
                            $receive($command, $data, $id);
                        }
                        if (!$failed) {
                            $failed = true;
                            throw StoreFailure::unreachable('lost');
                        }
                    }));
                    break;
                case 'halt':
                    $whole(engine(static fn () => throw new RuntimeException('refused')));
                    $halt = $of($instance)['halted'] ?? null;
                    if ($halt !== null) {
                        handle(engine($receive), $event);
                        tick(engine($receive));
                        if ($of($instance)['halted'] !== $halt || $halt['attempts'] !== 3) {
                            $broken[] = [$step, 'the halt did not stay', $halt, $of($instance)['halted']];
                        }
                        $repair = $step['repair'] === 'skip' ? instances()->skipInstance($instance, $halt['command']['id']) : instances()->retryInstance($instance);
                        if (!$repair['ok']) {
                            $broken[] = [$step, $repair];
                        }
                    }
            }
            // the step itself, or the event given again to an engine that works
            $whole(engine($receive));
            foreach (records()->find() as $doc) {
                if ($doc['position'] < ($positions[$doc['_id']] ?? -1) || ($doc['halted'] ?? null) !== null) {
                    $broken[] = [$step, 'position or halt', $positions, $doc];
                }
            }
        }
        $runs[$seed] = [
            'broken' => $broken,
            'sent' => array_map(static fn (array $e): mixed => json_decode($e['sent'], true) ?? $e['sent'], iterator_to_array(records('effects')->find([], ['sort' => ['at' => 1]]), false)),
            'records' => iterator_to_array(records()->find([], ['sort' => ['_id' => 1]]), false),
        ];
    }
    return $runs;
    PHP;

    // blueprint-test: P0006-5.faults-of-a-seed-change-nothing
    #[DataProvider('targets')]
    public function testTheFaultsOfASeedChangeNothing(string $target): void
    {
        $suite = Vectors::load('pm-schedule');
        $wanted = [];
        foreach ($suite['cases'] as $case) {
            $wanted[$case['input']['seed']] = $case['expect']['value'];
        }
        self::assertSame([], array_diff(range(1, 20), array_keys($wanted)));
        self::compare($target, $wanted);
    }

    // blueprint-test: P0006-5.faults-of-many-seeds-change-nothing
    #[DataProvider('targets')]
    #[Group('full')]
    public function testTheFaultsOfManySeedsChangeNothing(string $target): void
    {
        $seeds = range(1, 200);
        $wanted = App::once(App::files('library', $target), $target, '$def = new \App\Process\LoanWatchProcess();' . "\n" . FaultSchedule::PURE_RUN . 'return array_map(static fn (array $steps): array => $pureRun($def, $steps), $input);', array_map(self::steps(...), $seeds));
        self::compare($target, array_combine($seeds, $wanted));
    }

    /** @return list<array{step: array<string, mixed>, event: array<string, mixed>}> */
    private static function steps(int $seed): array
    {
        static $events = null;
        $events ??= Vectors::load('pm-schedule')['data']['events'];

        return array_map(static fn (array $step): array => ['step' => $step, 'event' => FaultSchedule::event($events, $step['event'], $step['instance'], $step['at'])], FaultSchedule::of($seed));
    }

    /** @param array<int, array<string, mixed>> $wanted by seed */
    private static function compare(string $target, array $wanted): void
    {
        self::withApp($target, static function (App $app) use ($wanted): void {
            foreach (array_chunk(array_keys($wanted), self::SEEDS_PER_RUN) as $seeds) {
                $got = $app->ask(self::BODY, array_combine($seeds, array_map(self::steps(...), $seeds)));
                foreach ($seeds as $seed) {
                    self::assertSame([], $got[$seed]['broken'], 'seed ' . $seed);
                    $fields = static fn (array $of, array $like): array => array_map(static fn (string $f): mixed => $of[$f] ?? null, array_combine(array_keys($like), array_keys($like)));
                    $want = $wanted[$seed];
                    $sent = array_map(static fn (array $c): array => ['id' => $c['id'], 'command' => $c['command'], 'data' => $c['data']], $want['sent']);
                    self::assertEquals([$sent, $want['records']], [$got[$seed]['sent'], array_map($fields, $got[$seed]['records'], $want['records'])], 'seed ' . $seed);
                    foreach ($got[$seed]['records'] as $doc) {
                        self::assertSame([], array_intersect_key($doc, ['failures' => 1, 'stepFailures' => 1, 'failingStep' => 1, 'parked' => 1]), 'seed ' . $seed);
                    }
                }
            }
        });
    }
}
