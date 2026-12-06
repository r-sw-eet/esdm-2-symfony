<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureRule;
use App\Shared\Subscription\Fanout;
use App\Shared\Subscription\Lanes;
use App\Shared\Subscription\MongoSubscriptions;
use App\Shared\Subscription\Registry;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * Events in flight per subscription (1001 M8, blueprint subscription.run): IN_FLIGHT lanes run events of
 * different keys at once, one key in order; the cursor is saved every SAVE_EVERY_MS over the gap-free
 * prefix and once on stop; a halt in a lane halts the subscription before its event. Lanes are forked
 * processes, so the handlers report through a file. Runs in the app image (pcntl, real MongoDB).
 */
final class FanoutLanesTest extends TestCase
{
    private Database $database;
    private string $log;

    protected function setUp(): void
    {
        $mongo = getenv('ESDM_TEST_MONGO_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($mongo) || $mongo === '' || !class_exists(Client::class) || !function_exists('pcntl_fork')) {
            self::markTestSkipped('needs the app image with ESDM_TEST_MONGO_URL and pcntl');
        }
        // a client of its own per test: a forked lane must not inherit a connection an earlier test opened
        $this->database = (new Client($mongo, [], ['disableClientPersistence' => true]))->selectDatabase('esdm_lanes_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
        $this->log = tempnam(sys_get_temp_dir(), 'lanes');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
        @unlink($this->log ?? '');
    }

    /** Catches a subscription that runs one event at a time: 32 keys of 200 ms each took 6.4 s. */
    public function testEventsOfDifferentKeysRunAtOnceAndOneKeyInOrder(): void
    {
        self::assertSame(16, Lanes::IN_FLIGHT);
        self::assertSame(1024, Fanout::WINDOW);
        self::assertSame(100, Fanout::SAVE_EVERY_MS);
        $events = [];
        for ($i = 1; $i <= 64; $i++) {
            $events[] = self::event($i, 'k' . ($i % 32));
        }
        $began = microtime(true);
        $cursors = $this->follow($events, static fn (array $e) => usleep(200_000));
        $took = microtime(true) - $began;

        self::assertLessThan(3.0, $took, 'two rounds of 32 keys over 16 lanes');
        self::assertSame(64, $cursors->position('s_1'), 'saved once on stop at the last event');
        $seen = $this->seen();
        self::assertCount(64, $seen);
        $byKey = [];
        foreach ($seen as [$key, $id]) {
            $byKey[$key][] = $id;
        }
        foreach ($byKey as $key => $ids) {
            $sorted = $ids;
            sort($sorted);
            self::assertSame($sorted, $ids, 'key ' . $key . ' in stream order');
        }
    }

    /** Catches a cursor that passes an event still running, or that waits for the stop to be saved. */
    public function testTheCursorIsSavedOverTheGapFreePrefixWhileEventsRun(): void
    {
        $events = [self::event(1, 'slow')];
        for ($i = 2; $i <= 20; $i++) {
            $events[] = self::event($i, 'fast' . $i);
        }
        $events[] = self::event(21, 'late');
        $database = $this->database;
        $probe = tempnam(sys_get_temp_dir(), 'probe');
        $cursors = $this->follow($events, static function (array $e) use ($database, $probe): void {
            if ($e['key'] === 'slow' || $e['key'] === 'late') {
                usleep($e['key'] === 'late' ? 1_500_000 : 800_000);
                $saved = (new MongoSubscriptions($database))->position('s_1');
                file_put_contents($probe, $e['key'] . '=' . json_encode($saved) . "\n", FILE_APPEND);
            }
        });
        self::assertSame("slow=null\nlate=20\n", file_get_contents($probe), 'nothing passes the running first event; then the prefix is saved while the last one runs');
        self::assertSame(21, $cursors->position('s_1'));
        @unlink($probe);
    }

    /** Catches a lane's halt that the subscription does not take over, or a cursor that passes it. */
    public function testAHaltInALaneHaltsTheSubscriptionBeforeItsEvent(): void
    {
        $events = [];
        for ($i = 1; $i <= 10; $i++) {
            $events[] = self::event($i, 'k' . $i);
        }
        $cursors = $this->follow($events, static function (array $e): void {
            if ($e['id'] === 5) {
                throw new \DomainException('poison');
            }
        }, stopAtS: 5);
        $status = $cursors->load('s_1');
        self::assertSame('halted', $status['state'] ?? null);
        self::assertSame(['id' => '5', 'type' => 'io.test.happened.v1'], $status['event']);
        self::assertSame(Failure::DETERMINISTIC_ATTEMPTS, $status['attempts']);
        self::assertSame(4, $cursors->position('s_1'), 'the cursor stays before the halted event');
    }

    /** @return array{id: string, subject: string, type: string, data: array<string, mixed>} */
    private static function event(int $id, string $key): array
    {
        return ['id' => (string) $id, 'subject' => '/t/' . $key, 'type' => 'io.test.happened.v1', 'data' => ['key' => $key]];
    }

    /**
     * Runs one subscription over the events with lanes until the stream has been quiet for $stopAfterMs.
     *
     * @param list<array<string, mixed>> $events
     * @param \Closure(array{id: int, key: string}): void $work
     */
    private function follow(array $events, \Closure $work, int $stopAfterMs = 300, int $stopAtS = 20): MongoSubscriptions
    {
        // a halted subscription reads nothing, so the clock stops it
        pcntl_signal(SIGALRM, static fn () => posix_kill(posix_getpid(), SIGTERM));
        pcntl_alarm($stopAtS);
        $cursors = new MongoSubscriptions($this->database);
        $quiet = static fn () => null;
        $log = $this->log;
        $rule = new FailureRule(new Registry($cursors, $quiet), $quiet, null, static fn (int $ms) => usleep(min($ms, 50) * 1000));
        $fanout = new Fanout($rule, $cursors, $quiet);
        $fanout->define(
            's_1',
            '/t',
            ['io.test.happened.v1'],
            static fn (array $event): array => ['id' => (int) $event['id'], 'key' => (string) $event['data']['key']],
            static function (array $event) use ($work, $log): void {
                $work($event);
                file_put_contents($log, $event['key'] . ' ' . $event['id'] . "\n", FILE_APPEND | LOCK_EX);
            },
            static fn (array $event): string => $event['key'],
        );
        $fanout->forkLanes($cursors, $quiet);
        $fanout->start();
        $stream = new class ($events, $stopAfterMs) {
            private int $after = -1;
            private ?float $quietSince = null;

            /** @param list<array<string, mixed>> $events */
            public function __construct(private readonly array $events, private readonly int $stopAfterMs)
            {
            }

            public function observe(string $root, int $after): void
            {
                $this->after = $after;
            }

            /** @return list<array<string, mixed>> */
            public function take(int $max, int $waitMs): array
            {
                $page = array_values(array_filter($this->events, fn (array $e): bool => (int) $e['id'] > $this->after));
                $page = array_slice($page, 0, $max);
                if ($page === []) {
                    // the runner asks for a long wait only while no lane runs: quiet from then on
                    if ($waitMs < 1000) {
                        $this->quietSince = null;
                        usleep(min($waitMs, 50) * 1000);

                        return [];
                    }
                    $this->quietSince ??= microtime(true);
                    if ((microtime(true) - $this->quietSince) * 1000 >= $this->stopAfterMs) {
                        posix_kill(posix_getpid(), SIGTERM);
                    }
                    usleep(min($waitMs, 50) * 1000);

                    return [];
                }
                $this->after = (int) $page[count($page) - 1]['id'];

                return $page;
            }

            public function close(): void
            {
            }
        };
        self::assertSame(0, $fanout->follow($stream));
        pcntl_alarm(0);
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        unset($fanout);
        gc_collect_cycles();

        return $cursors;
    }

    /** @return list<array{0: string, 1: int}> */
    private function seen(): array
    {
        $seen = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$key, $id] = explode(' ', $line);
            $seen[] = [$key, (int) $id];
        }

        return $seen;
    }
}
