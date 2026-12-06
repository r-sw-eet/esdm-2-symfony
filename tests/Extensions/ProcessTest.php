<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use App\Shared\External\ExternalCall;
use App\Shared\External\HandlerDefinition;
use App\Shared\External\HandlerRunner;
use App\Shared\Process\CommandBus;
use App\Shared\Process\CommandRejected;
use App\Shared\Process\EventFeed;
use App\Shared\Process\FeedEvent;
use App\Shared\Process\ProcessDefinition;
use App\Shared\Process\ProcessRunner;
use App\Shared\Process\ProcessStore;
use App\Shared\Subscription\Budget;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\Claims;
use App\Shared\Subscription\Cursors;
use App\Shared\Subscription\FailureRule;
use App\Shared\Subscription\TransientFailure;
use Esdm\Generator\Adapter\Common\ProcessSpec;
use Esdm\Generator\Tests\Adapter\StoreWrites;
use PHPUnit\Framework\TestCase;

/** Proposal 0006: the compiled trial-expiry manager, run by the runtime over an in-memory store. */
final class ProcessTest extends TestCase
{
    private const T0 = '2026-01-01T00:00:00Z';

    private MemoryFeed $feed;
    private MemoryStore $store;
    private RecordingBus $bus;
    private ProcessRunner $runner;
    private ProcessDefinition $definition;
    private float $clock = 0.0;

    /** The clock a pass's budget reads: a test moves it to let a pass run out of time. */
    private float $held = 0.0;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $model = Fixtures::model('trials');
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $model->processManagers[0], $model), 'ProcessTest\\Trials', 'TrialExpiryProcess');
        /** @var ProcessDefinition $definition */
        $definition = new $class();
        $this->definition = $definition;
        $this->feed = new MemoryFeed();
        $this->store = new MemoryStore();
        $this->bus = new RecordingBus();
        $this->clock = 0.0;
        $this->held = 0.0;
        $this->log = [];
        $this->runner = $this->runner();
    }

    /** A runner on the test's clocks, so no test waits and none depends on how fast the box is. */
    private function runner(?FailureRule $guard = null, ?CommandBus $bus = null, ?EventFeed $feed = null): ProcessRunner
    {
        return new ProcessRunner(
            $this->store,
            $feed ?? $this->feed,
            $bus ?? $this->bus,
            [$this->definition],
            $this->store,
            function (string $line): void {
                $this->log[] = $line;
            },
            $guard ?? $this->guard(),
            fn (): float => $this->clock,
        );
    }

    private function at(int $seconds): \DateTimeImmutable
    {
        return (new \DateTimeImmutable(self::T0))->modify('+' . $seconds . ' seconds');
    }

    private function started(string $id, bool $paid, int $second = 0): void
    {
        $this->feed->add('trials.account.trial-started', ['id' => $id, 'plan' => 'pro', 'paid' => $paid], $this->at($second));
    }

    /** Catches a timer that fires on the clock of the event read instead of the trial's start. */
    public function testThePaidTrialEndsAfterThreeSecondsWithOneMove(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        self::assertSame([], $this->bus->sent, 'no move before the timer is due');

        $this->runner->tick($this->at(3));
        self::assertSame([['move-to-free-plan', ['id' => 'a']]], array_map(static fn (array $s): array => [$s[0], $s[1]], $this->bus->sent));
        self::assertTrue($this->store->load('trial-expiry', 'a')['retired']);

        $this->runner->tick($this->at(10));
        self::assertCount(1, $this->bus->sent, 'a retired instance sends nothing more');
    }

    /** Catches a timer step named by its arming alone: the family names it `timer:<name>:<armingId>`. */
    public function testAFailingTimerStepIsNamedByItsTimerAndArming(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $timers = $this->store->load('trial-expiry', 'a')['timers'];
        self::assertCount(1, $timers);
        $name = (string) array_key_first($timers);

        $this->store->failSaves = 1;
        $this->runner->tick($this->at(3));

        $failures = $this->store->load('trial-expiry', 'a')['stepFailures'] ?? null;
        self::assertSame(['step' => 'timer:' . $name . ':' . $timers[$name]['armingId'], 'count' => 1], $failures, implode("\n", $this->log));
    }

    /** Catches a timer that waits for the next safety poll: the idle wait ends at the earliest due timer. */
    public function testTheIdleWaitEndsAtTheEarliestDueTimer(): void
    {
        $this->runner->start();
        self::assertSame(250, $this->runner->untilDueMs(250, $this->at(0)), 'no timer: the safety poll');
        $this->started('a', true);
        $this->runner->tick($this->at(0));
        self::assertNotSame([], $this->store->load('trial-expiry', 'a')['timers']);
        self::assertSame(120, $this->runner->untilDueMs(250, $this->at(3)->modify('-120 milliseconds')), 'the wait ends when the timer is due');
        self::assertSame(250, $this->runner->untilDueMs(250, $this->at(2)), 'a timer far off: the safety poll');
        self::assertSame(0, $this->runner->untilDueMs(250, $this->at(4)), 'an overdue timer: no wait');
        foreach (['pg', 'esdb'] as $target) {
            $worker = Fixtures::files('trials', $target)['src/Shared/Process/ProcessWorkerCommand.php'];
            self::assertStringContainsString('$idle = $runner->untilDueMs(self::TICK_MS);', $worker, $target);
        }
    }

    /** Catches a cancelled or retired timer that still fires (no arming id check, no cleanup). */
    public function testASubscriptionBeforeTheEndRetiresTheInstanceAndItsTimer(): void
    {
        $this->runner->start();
        $this->started('b', true);
        $this->runner->tick($this->at(1));
        $this->feed->add('trials.account.subscribed', ['id' => 'b', 'plan' => 'pro'], $this->at(2));
        $this->runner->tick($this->at(2));
        $this->runner->tick($this->at(5));

        self::assertSame([], $this->bus->sent);
        self::assertSame('subscribed', $this->store->load('trial-expiry', 'b')['state']['outcome']);
        self::assertSame([], $this->store->load('trial-expiry', 'b')['timers']);
    }

    /** Catches an end condition that is checked before the reaction's set, or not at all. */
    public function testAFreeTrialRetiresInTheSameStep(): void
    {
        $this->runner->start();
        $this->started('c', false);
        $this->runner->tick($this->at(0));
        $this->runner->tick($this->at(5));

        self::assertSame([], $this->bus->sent);
        self::assertTrue($this->store->load('trial-expiry', 'c')['retired']);
    }

    /** Catches a manager deployed into a running system that replays history (0006 §4). */
    public function testItStartsAtTheEndOfTheFeed(): void
    {
        $this->started('old', true);
        $this->runner->start();
        $this->runner->tick($this->at(10));

        self::assertNull($this->store->load('trial-expiry', 'old'));
        self::assertSame([], $this->bus->sent);
    }

    /** Catches random command ids: a redispatch after a crash must carry the same id. */
    public function testTheCommandIdIsDeterministic(): void
    {
        $ids = [];
        foreach ([1, 2] as $run) {
            $this->setUp();
            $this->runner->start();
            $this->started('a', true);
            $this->runner->tick($this->at(1));
            $this->runner->tick($this->at(3));
            $ids[] = $this->bus->sent[0][2];
        }
        self::assertSame($ids[0], $ids[1]);
        self::assertMatchesRegularExpression('/^trial-expiry:a:[0-9a-f-]{36}:0$/', $ids[0]);
    }

    /** Catches an outbox that is dropped when dispatch fails, so the command would be lost. */
    public function testAFailedDispatchIsRetriedAndARejectionIsFinal(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $this->bus->failNext = 1;
        $this->runner->tick($this->at(3));
        self::assertSame([], $this->bus->sent);
        $this->clock += 60_000;
        $this->runner->tick($this->at(4));
        self::assertCount(1, $this->bus->sent);

        $this->bus->reject = true;
        $this->started('d', true, 4);
        $this->runner->tick($this->at(4));
        $this->runner->tick($this->at(8));
        $this->runner->tick($this->at(9));
        self::assertSame([], $this->store->load('trial-expiry', 'd')['outbox'], 'a rejected command leaves the outbox');
    }

    private function guard(): FailureRule
    {
        $this->clock = 0.0;

        return new FailureRule(null, function (string $level, string $line): void {
            $this->log[] = strtoupper($level) . ' ' . $line;
        }, fn (): float => $this->clock, static function (): void {
        });
    }

    /** Catches a feed that halts the instance on a store failure and moves on, so the start event is lost. */
    public function testAStoreFailureOnTheFeedHaltsTheFeedOnItsEvent(): void
    {
        $guard = $this->guard();
        $runner = $this->runner($guard);
        $runner->start();
        $this->started('a', true);
        $this->store->failSaves = 99;
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(1));
            $this->clock += 60_000;
        }

        self::assertTrue($guard->isHalted('pm_trial_expiry_1'));
        self::assertNull($this->store->feedPosition('trial-expiry'), 'the cursor stays before the event: no position yet');
        self::assertSame(3, $this->store->saveAttempts, 'three attempts, then no more until a restart');
    }

    /**
     * Catches a stored event whose payload breaks its type's schema reaching a manager (D7): the check
     * is a counted step, so the third failure halts on the event and no command goes out.
     */
    public function testAnEventThatBreaksItsSchemaHaltsTheManagerAndSendsNothing(): void
    {
        $guard = $this->guard();
        $runner = $this->runner($guard);
        $runner->start();
        $fields = ['trials.account.trial-started' => ['id' => 'string', 'plan' => 'string', 'paid' => 'boolean']];
        $this->feed->events[] = FeedEvent::of([
            'id' => '0', 'subject' => '/account/12345', 'type' => 'trials.account.trial-started', 'time' => '2026-01-01T00:00:00.000Z',
            'data' => ['payload' => ['id' => 12345, 'plan' => 'pro', 'paid' => 'x'], 'nimbusMeta' => ['correlationid' => 'c']],
        ], $fields);
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(5));
            $this->clock += 60_000;
        }

        self::assertTrue($guard->isHalted('pm_trial_expiry_1'));
        self::assertSame([], $this->bus->sent);
        self::assertNull($this->store->load('trial-expiry', '12345'));
        self::assertNull($this->store->feedPosition('trial-expiry'), 'the cursor stays before the event: no position yet');
    }

    /** Catches a feed that gives up on a store that is briefly unreachable. */
    public function testAnUnreachableStoreOnTheFeedIsRetriedUntilItPasses(): void
    {
        $guard = $this->guard();
        $runner = $this->runner($guard);
        $runner->start();
        $this->started('a', true);
        $this->store->failSaves = 6;
        $this->store->saveError = new \RuntimeException('SQLSTATE[08006] [7] connection refused');
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(1));
            $this->clock += 60_000;
        }

        self::assertFalse($guard->isHalted('pm_trial_expiry_1'));
        self::assertSame(0, $this->store->feedPosition('trial-expiry'));
        self::assertNotNull($this->store->load('trial-expiry', 'a'));
    }

    /** Catches a lost race of an emitted command taken for a final rejection and dropped from the outbox. */
    public function testACommandThatLostARaceStaysInTheOutbox(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $this->bus->lostRaces = 2;
        $this->runner->tick($this->at(3));
        self::assertSame([], $this->bus->sent);
        self::assertCount(1, $this->store->load('trial-expiry', 'a')['outbox'], 'kept for the next pass');
        $this->clock += 60_000;
        $this->runner->tick($this->at(4));
        $this->clock += 60_000;
        $this->runner->tick($this->at(5));
        self::assertCount(1, $this->bus->sent);
        self::assertSame([], $this->store->load('trial-expiry', 'a')['outbox']);
    }

    /**
     * Catches an at-most-once call dropped for good by a crash between its claim and the call: at the
     * restart it goes out again, once, with the idempotency key it had, so the provider drops a repeat.
     */
    public function testAnAtMostOnceCallUnderWayAtACrashGoesOutAgainWithItsKey(): void
    {
        $handler = new KeyedHandler();
        $runner = new HandlerRunner($this->feed, [$handler], $this->store, static function (): void {
        }, $this->guard());
        $runner->start();
        $this->started('a', true);
        // the worker died after the claim, before or during the call: the cursor is still before the event
        $this->store->claim('handler_welcome_1', 0);
        $runner->tick();
        $runner->tick();

        self::assertSame([\App\Shared\Subscription\Causation::causationId('handler_welcome_1', '0')], $handler->keys, 'once, with its key');
        self::assertSame(0, $this->store->feedPosition('handler:welcome'));
        self::assertNull($this->store->claimed('handler_welcome_1'));
    }

    /** Catches an event handler that tries twice and then skips the event, moving its cursor on. */
    public function testAFailingHandlerHaltsOnItsEventAndNeverSkipsIt(): void
    {
        foreach ([false => 'at-least-once', true => 'at-most-once'] as $atMostOnce => $what) {
            $this->setUp();
            $guard = $this->guard();
            $handler = new FailingHandler((bool) $atMostOnce);
            $runner = new HandlerRunner($this->feed, [$handler], $this->store, static function (): void {
            }, $guard);
            $runner->start();
            $this->started('a', true);
            $this->started('b', true);
            for ($pass = 0; $pass < 10; $pass++) {
                $runner->tick();
                $this->clock += 60_000;
            }

            self::assertSame(['a', 'a', 'a'], $handler->seen, $what . ': three attempts at the first event, nothing after it');
            self::assertTrue($guard->isHalted('handler_welcome_1'), $what);
            self::assertNull($this->store->feedPosition('handler:welcome'), $what . ': the cursor stays before the event: no position yet');
        }
    }

    /**
     * Catches a provider that always answers 5xx or 429 read as an outage: such a run counts and halts at 3
     * (1002 section 16); only a provider that cannot be reached stays retrying with nothing counted.
     */
    public function testAnOutboundCallAnswered5xxHaltsAtThreeAndAnUnreachableProviderOnlyRetries(): void
    {
        $router = sys_get_temp_dir() . '/esdm-provider-' . getmypid() . '.php';
        file_put_contents($router, '<?php http_response_code((int) ($_GET["status"] ?? 500)); echo "{}";');
        $port = 18790;
        $server = proc_open(['php', '-S', '127.0.0.1:' . $port, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
                usleep(100_000);
            }
            foreach (['500', '503', '429'] as $status) {
                $this->setUp();
                $guard = $this->guard();
                $handler = new HttpHandler('http://127.0.0.1:' . $port . '/?status=' . $status);
                $runner = new HandlerRunner($this->feed, [$handler], $this->store, static function (): void {
                }, $guard);
                $runner->start();
                $this->started('a', true);
                $began = microtime(true);
                for ($pass = 0; $pass < 6; $pass++) {
                    $runner->tick();
                    $this->clock += 60_000;
                }
                self::assertGreaterThanOrEqual(3 * ExternalCall::ROUND_PAUSE_MS / 1000, microtime(true) - $began, $status . ': the second round of each run waits its pause');
                $row = $this->statusOf($guard, 'handler_welcome_1');
                self::assertTrue($guard->isHalted('handler_welcome_1'), $status . ' halts');
                self::assertSame(3, (int) $row['attempts'], $status . ': three runs');
                self::assertSame(3, $handler->runs, $status . ': no run after the halt');
            }

            $this->setUp();
            $guard = $this->guard();
            $handler = new HttpHandler('http://127.0.0.1:1/');
            $runner = new HandlerRunner($this->feed, [$handler], $this->store, static function (): void {
            }, $guard);
            $runner->start();
            $this->started('a', true);
            for ($pass = 0; $pass < 6; $pass++) {
                $runner->tick();
                $this->clock += 60_000;
            }
            $row = $this->statusOf($guard, 'handler_welcome_1');
            self::assertFalse($guard->isHalted('handler_welcome_1'), 'an unreachable provider never halts');
            self::assertSame('retrying', $row['state']);
            self::assertSame(0, (int) $row['attempts'], 'nothing counted');
            self::assertGreaterThanOrEqual(6, $handler->runs);
        } finally {
            proc_terminate($server);
            proc_close($server);
            @unlink($router);
        }
    }

    /** @return array<string, mixed> */
    private function statusOf(FailureRule $guard, string $id): array
    {
        foreach ($guard->statuses() as $row) {
            if (($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        self::fail('no status for ' . $id);
    }

    /** Catches a feed that writes its cursor once per event, every event it ignores included. */
    public function testEventsAManagerIgnoresMoveItsCursorOncePerBatch(): void
    {
        $this->runner->start();
        $writes = $this->store->positionWrites;
        for ($i = 0; $i < 50; $i++) {
            $this->feed->add('trials.account.renamed', ['id' => 'x' . $i], $this->at(0));
        }
        $this->runner->tick($this->at(0));

        self::assertSame(49, $this->store->feedPosition('trial-expiry'));
        self::assertSame(1, $this->store->positionWrites - $writes);
    }

    /** Catches a pass that commits per reaction: each commit is a flush, and each command a turn at the append lock. */
    public function testAPassCommitsOnceHoweverManyInstancesReact(): void
    {
        $this->runner->start();
        for ($i = 0; $i < 40; $i++) {
            $this->started('t' . $i, true);
        }
        $commits = $this->store->commits;
        $this->runner->tick($this->at(1));
        self::assertSame(1, $this->store->commits - $commits, 'the 40 starts are one commit');

        $this->runner->tick($this->at(3));
        self::assertCount(40, $this->bus->sent, 'every trial moved in the one pass');
        self::assertSame(2, $this->store->commits - $commits, 'and so are the 40 timers with their commands');
    }

    /** A runner whose commands each write their trial's id to the store. */
    private function writing(StoreWrites $writes): ProcessRunner
    {
        $runner = $this->runner(null, new WritingBus($writes));
        $runner->start();

        return $runner;
    }

    /** Catches a pass that holds its commands back as one write, and an outbox emptied before a command's write is in. */
    public function testEachCommandOfAPassIsAWriteOfItsOwn(): void
    {
        $writes = new StoreWrites();
        $runner = $this->writing($writes);
        for ($i = 0; $i < 40; $i++) {
            $this->started('t' . $i, true);
        }
        $runner->tick($this->at(1));
        $waiting = null;
        $writes->beforeWrite = function (string $what) use (&$waiting): void {
            $waiting ??= $this->store->load('trial-expiry', $what)['outbox'] ?? [];
        };
        $pages = count($this->store->pages);
        $runner->tick($this->at(3));

        self::assertSame(40, $writes->requests, 'one request to the store per command');
        self::assertCount(40, $writes->stored);
        self::assertCount(1, (array) $waiting, 'while its write is out, the command is still in its outbox');
        self::assertSame([], $this->store->pending('trial-expiry'), 'and leaves it once the write is in');
        self::assertSame([Budget::READ_AHEAD], array_values(array_unique(array_slice($this->store->pages, $pages, 2))), 'a pass asks for a page of instances, never for all of them');
    }

    /** Catches a refused command that the store sees but the count does not: three refusals halt. */
    public function testACommandTheStoreRefusesIsRefusedExactlyThreeTimes(): void
    {
        $writes = new StoreWrites();
        $writes->poison = 'p';
        $runner = $this->writing($writes);
        $this->started('p', true);
        $runner->tick($this->at(1));
        for ($pass = 0; $pass < 12; $pass++) {
            $runner->tick($this->at(3));
            $this->clock += 60_000;
            $this->started('n' . $pass, true);
        }

        self::assertTrue($this->store->load('trial-expiry', 'p')['halted'] ?? false, implode("\n", $this->log));
        self::assertSame(3, $writes->poisoned, 'three strikes, none uncounted and none after the halt');
        self::assertContains('n0', $writes->stored, 'the other instances go on');
    }

    /** Catches a domain refusal counted like a refusal of the command itself: it is final after one send, never three. */
    public function testADomainRefusalOfACommandIsFinalAfterOneSend(): void
    {
        $writes = new StoreWrites();
        $writes->poison = 'p';
        // the bus reads the write side's INVARIANT_VIOLATION answer as a domain refusal
        $writes->refusal = static fn (string $what): \Throwable => new CommandRejected('409 the boundary refuses ' . $what);
        $runner = $this->writing($writes);
        $this->started('p', true);
        $runner->tick($this->at(1));
        for ($pass = 0; $pass < 6; $pass++) {
            $runner->tick($this->at(3));
            $this->clock += 60_000;
        }

        self::assertFalse($this->store->load('trial-expiry', 'p')['halted'] ?? false, implode("\n", $this->log));
        self::assertSame(1, $writes->poisoned, 'one send, then the reaction is done');
        self::assertSame([], $this->store->load('trial-expiry', 'p')['outbox'] ?? null);
        self::assertNotEmpty(preg_grep('/ \S+:\d+ rejected: 409 the boundary refuses p/', $this->log), 'logged with the command id');
    }

    /** Catches a halt that names only the wrapper of its error, which hides whether a race or a broken command halted it. */
    public function testAHaltNamesTheRootCauseOfAWrappedError(): void
    {
        $writes = new StoreWrites();
        $writes->poison = 'p';
        $writes->refusal = static fn (string $what): \Throwable => new \RuntimeException('concurrency error', 0, new \RuntimeException('schema conflict: event ' . $what . ' does not match its schema'));
        $runner = $this->writing($writes);
        $this->started('p', true);
        $runner->tick($this->at(1));
        for ($pass = 0; $pass < 6; $pass++) {
            $runner->tick($this->at(3));
            $this->clock += 60_000;
        }

        $halt = $this->store->load('trial-expiry', 'p')['haltedBy'] ?? [];
        self::assertStringContainsString('concurrency error', (string) ($halt['error'] ?? ''), implode("\n", $this->log));
        self::assertStringContainsString('schema conflict: event p does not match its schema', (string) ($halt['error'] ?? ''));
    }

    /** Catches a refused command among others that is sent more than three times, or holds the others back. */
    public function testACommandRefusedAmongOthersIsSentExactlyThreeTimes(): void
    {
        $writes = new StoreWrites();
        $writes->poison = 'p';
        $runner = $this->writing($writes);
        foreach (['a', 'b', 'p', 'c', 'd'] as $id) {
            $this->started($id, true);
        }
        $runner->tick($this->at(1));
        for ($pass = 0; $pass < 12; $pass++) {
            $runner->tick($this->at(3));
            $this->clock += 60_000;
        }

        self::assertTrue($this->store->load('trial-expiry', 'p')['halted'] ?? false, implode("\n", $this->log));
        self::assertSame(3, $writes->poisoned, 'three sends of p');
        $stored = $writes->stored;
        sort($stored);
        self::assertSame(['a', 'b', 'c', 'd'], $stored, 'the others go in once each');
        foreach (['a', 'b', 'c', 'd'] as $id) {
            self::assertFalse($this->store->load('trial-expiry', $id)['halted'] ?? false, $id);
        }
    }

    /** Catches a refused command whose count a restart clears, or an innocent instance halted for it. */
    public function testARestartAfterEachRefusalNeverHaltsAnInnocentInstance(): void
    {
        $writes = new StoreWrites();
        $writes->poison = 'p';
        $runner = $this->writing($writes);
        foreach (['a', 'b', 'p', 'c', 'd'] as $id) {
            $this->started($id, true);
        }
        $runner->tick($this->at(1));
        for ($pass = 0; $pass < 12; $pass++) {
            $this->writing($writes)->tick($this->at(3));
            $this->clock += 60_000;
        }

        self::assertTrue($this->store->load('trial-expiry', 'p')['halted'] ?? false, implode("\n", $this->log));
        self::assertSame(3, $writes->poisoned, 'p is sent exactly three times across the restarts');
        foreach (['a', 'b', 'c', 'd'] as $id) {
            self::assertFalse($this->store->load('trial-expiry', $id)['halted'] ?? false, $id . ' halted for p');
        }
        $stored = $writes->stored;
        sort($stored);
        self::assertSame(['a', 'b', 'c', 'd'], $stored);
    }

    /** Catches an outbox emptied although the store never answered, and a failed write that blocks the passes after it. */
    public function testACommandStaysInItsOutboxWhileTheStoreIsDown(): void
    {
        $writes = new StoreWrites();
        $writes->down = true;
        $runner = $this->writing($writes);
        $this->started('a', true);
        $this->started('b', true);
        $runner->tick($this->at(1));
        $runner->tick($this->at(3));
        self::assertSame([], $writes->stored);
        self::assertCount(2, $this->store->pending('trial-expiry'), 'kept for the next pass');

        $writes->down = false;
        $this->clock += 60_000;
        $runner->tick($this->at(4));
        self::assertSame(['a', 'b'], $writes->stored);
        self::assertSame([], $this->store->pending('trial-expiry'));
    }

    /** Catches an owed command retried on a pace of its own instead of the family's (500 ms doubling to 30 s, M5). */
    public function testAnOwedCommandIsSentAgainOnTheFamilyPace(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $this->bus->failFor['a'] = new TransientFailure('move-to-free-plan lost a concurrent write');
        $sends = [];
        $this->bus->onDispatch = function (array $payload) use (&$sends): void {
            $sends[] = $this->clock;
        };
        while ($this->clock < 100_000) {
            $this->runner->tick($this->at(3));
            $this->clock += 100;
        }

        $gaps = [];
        for ($i = 1; $i < count($sends); $i++) {
            $gaps[] = (int) ($sends[$i] - $sends[$i - 1]);
        }
        self::assertSame([500, 1000, 2000, 4000, 8000, 16000, 30000, 30000], array_slice($gaps, 0, 8));
        self::assertFalse($this->store->load('trial-expiry', 'a')['halted'], 'a lost race never counts');
    }

    /** Catches an outbox command that is sent again and again for ever, with no word in health. */
    public function testACommandThatKeepsFailingHaltsItsInstanceOnTheThirdFailure(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->started('b', true);
        $this->runner->tick($this->at(1));
        $this->bus->failFor['a'] = new \RuntimeException('move-to-free-plan answered 500');
        for ($pass = 0; $pass < 10; $pass++) {
            $this->runner->tick($this->at(3));
            $this->clock += 60_000;
        }

        $halted = $this->store->load('trial-expiry', 'a');
        self::assertTrue($halted['halted'], 'three failures halt the instance');
        self::assertSame(4, $this->bus->attempts, 'three attempts at the failing command, one at the other instance, none after the halt');
        self::assertCount(1, $halted['outbox'], 'the command it stopped at is kept');
        self::assertStringStartsWith('command:', $halted['haltedBy']['step']);
        self::assertStringContainsString('answered 500', $halted['haltedBy']['error']);
        self::assertSame([], $this->store->pending('trial-expiry'), 'a halted instance is not asked for again');
        self::assertCount(1, array_filter($this->log, static fn (string $line): bool => str_starts_with($line, 'CRITICAL Process trial-expiry instance a halted on ')), implode("\n", $this->log));
        self::assertSame(['a' => false, 'b' => true], ['a' => in_array('a', array_column(array_column($this->bus->sent, 1), 'id'), true), 'b' => in_array('b', array_column(array_column($this->bus->sent, 1), 'id'), true)], 'the other instance went on');
    }

    /** R6-6: an \Error thrown by a step counts on its instance and halts it at 3; the subscription keeps running. */
    public function testAnErrorThrownInAStepHaltsTheInstanceNotTheSubscription(): void
    {
        $this->definition = new FailingStepDefinition($this->definition, 'a', static fn (): \Throwable => new \Error('Call to undefined method on a broken step'));
        $guard = $this->guard();
        $runner = $this->runner($guard);
        $runner->start();
        $this->started('a', true);
        $this->started('b', true);
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(1));
            $this->clock += 60_000;
        }

        $halted = $this->store->load('trial-expiry', 'a');
        self::assertNotNull($halted, implode("\n", $this->log));
        self::assertNotFalse($halted['halted'] ?? false, 'three Errors halt the instance: ' . implode("\n", $this->log));
        self::assertSame(3, $this->definition->throws, 'three attempts, none after the halt');
        self::assertStringContainsString('broken step', $halted['haltedBy']['error']);
        self::assertFalse($guard->isHalted('pm_trial_expiry_1'), 'the subscription is not halted');
        self::assertSame('running', array_column($guard->statuses(), null, 'id')['pm_trial_expiry_1']['state']);
        self::assertNotNull($this->store->load('trial-expiry', 'b'), 'the other instance went on');
    }

    /** R6-6: an \Error thrown by a send counts in the instance's failures and halts it at 3; the subscription keeps running. */
    public function testAnErrorThrownInASendHaltsTheInstanceNotTheSubscription(): void
    {
        $guard = $this->guard();
        $runner = $this->runner($guard);
        $runner->start();
        $this->started('a', true);
        $this->started('b', true);
        $runner->tick($this->at(1));
        $this->bus->failFor['a'] = new \Error('Call to a member function on null in the bus');
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(3));
            $this->clock += 60_000;
        }

        $halted = $this->store->load('trial-expiry', 'a');
        self::assertTrue($halted['halted'], 'three Errors halt the instance: ' . implode("\n", $this->log));
        self::assertSame(4, $this->bus->attempts, 'three attempts at the failing command, one at the other instance');
        self::assertStringStartsWith('command:', $halted['haltedBy']['step']);
        self::assertFalse($guard->isHalted('pm_trial_expiry_1'), 'the subscription is not halted');
        self::assertSame('running', array_column($guard->statuses(), null, 'id')['pm_trial_expiry_1']['state']);
        self::assertContains('b', array_column(array_column($this->bus->sent, 1), 'id'), 'the other instance went on');
    }

    /** R6-6: a step error whose text cannot be read is still counted on its instance as fatal, under a fixed text. */
    public function testAStepErrorWhoseTextThrowsHaltsTheInstanceNotTheSubscription(): void
    {
        $this->definition = new FailingStepDefinition($this->definition, 'a', static fn (): \Throwable => new UnreadableError());
        $guard = $this->guard();
        $runner = $this->runner($guard);
        $runner->start();
        $this->started('a', true);
        $this->started('b', true);
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(1));
            $this->clock += 60_000;
        }

        $halted = $this->store->load('trial-expiry', 'a');
        self::assertNotFalse($halted['halted'] ?? false, 'three failures halt the instance: ' . implode("\n", $this->log));
        self::assertSame(3, $this->definition->throws);
        self::assertStringContainsString(Failure::UNREADABLE, $halted['haltedBy']['error']);
        self::assertSame('running', array_column($guard->statuses(), null, 'id')['pm_trial_expiry_1']['state']);
        self::assertNotNull($this->store->load('trial-expiry', 'b'), 'the other instance went on');
    }

    /** R6-6: the same for a send. */
    public function testASendErrorWhoseTextThrowsHaltsTheInstanceNotTheSubscription(): void
    {
        $guard = $this->guard();
        $runner = $this->runner($guard);
        $runner->start();
        $this->started('a', true);
        $this->started('b', true);
        $runner->tick($this->at(1));
        $this->bus->failFor['a'] = new UnreadableError();
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(3));
            $this->clock += 60_000;
        }

        $halted = $this->store->load('trial-expiry', 'a');
        self::assertTrue($halted['halted'], 'three failures halt the instance: ' . implode("\n", $this->log));
        self::assertSame(4, $this->bus->attempts);
        self::assertStringContainsString(Failure::UNREADABLE, $halted['haltedBy']['error']);
        self::assertSame('running', array_column($guard->statuses(), null, 'id')['pm_trial_expiry_1']['state']);
        self::assertContains('b', array_column(array_column($this->bus->sent, 1), 'id'), 'the other instance went on');
    }

    /** R6-6: every judgement of an unreadable error answers fatal instead of throwing. */
    public function testAnUnreadableErrorIsJudgedFatalWithAFixedText(): void
    {
        $error = new \RuntimeException('wrapped', 0, new UnreadableError());
        self::assertFalse(Failure::isTransient($error));
        self::assertFalse(Failure::isConfiguration($error));
        self::assertFalse(Failure::isDomainRefusal(new RefusingCodeError()));
        self::assertSame(Failure::FATAL, Failure::classify($error));
        self::assertSame('RuntimeException: wrapped, caused by ' . Failure::UNREADABLE, Failure::describe($error));
        self::assertSame(Failure::UNREADABLE, Failure::message(new UnreadableError()));
    }

    /** R6-6: a cause chain is read to 32 links at most; R6-7: a handle the driver closed under the call is an outage. */
    public function testACauseChainIsReadToThirtyTwoLinksAndAClosedHandleIsAnOutage(): void
    {
        $build = static function (int $transientAt): \Throwable {
            $error = null;
            for ($link = 40; $link >= 1; $link--) {
                $error = $link === $transientAt ? new TransientFailure('lost', 0, $error) : new \RuntimeException('link ' . $link, 0, $error);
            }

            return $error;
        };
        self::assertTrue(Failure::isTransient($build(32)), 'the 32nd link is read');
        self::assertFalse(Failure::isTransient($build(33)), 'the 33rd is not');
        self::assertCount(Failure::CHAIN_LINKS, explode(', caused by ', Failure::describe($build(0))));

        self::assertTrue(Failure::isTransient(new \Error('The connection to the database has been closed')));
        self::assertFalse(Failure::isTransient(new \Error('Call to undefined method')));
    }

    /** Catches a later event of the instance that clears the count of a command still failing in its outbox: a fourth send. */
    public function testALaterEventOfTheInstanceKeepsTheCountOfItsFailingCommand(): void
    {
        $model = Fixtures::model('library');
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $model->processManagers[0], $model), 'ProcessTest\\Library', 'LoanWatchProcess');
        $this->definition = new $class();
        $runner = $this->runner();
        $runner->start();
        $charges = 0;
        $this->bus->onDispatch = static function (array $payload) use (&$charges): void {
            if (isset($payload['loanId'])) {
                $charges++;

                throw new \RuntimeException('the store refuses the fine');
            }
        };
        $this->feed->add('library.loan.loan-opened', ['id' => 'l1', 'copyId' => 'c1', 'readerId' => 'r1', 'remindAt' => '2027-01-01T00:00:00Z', 'dueAt' => '2027-02-01T00:00:00Z'], $this->at(0));
        $this->feed->add('library.loan.loan-overdue', ['id' => 'l1'], $this->at(1));
        $runner->tick($this->at(2));
        self::assertSame(1, $charges, implode("\n", $this->log));
        $this->feed->add('library.loan.loan-returned', ['id' => 'l1', 'returnedOn' => '2026-01-10'], $this->at(3));
        for ($pass = 0; $pass < 10; $pass++) {
            $this->clock += 60_000;
            $runner->tick($this->at(4));
        }

        self::assertTrue($this->store->load('loan-watch', 'l1')['halted'] ?? false, implode("\n", $this->log));
        self::assertSame(3, $charges, 'three sends of the fine in all, the return between them changes nothing');
        self::assertNotContains('shelve-copy', array_column($this->bus->sent, 0), 'and the command behind it waits');
    }

    /** Catches an outbox command id other than the family's `<process>:<instance>:<trigger>:<index>`, which ops and logs name. */
    public function testAnOutboxCommandIdNamesItsProcessInstanceTriggerAndIndex(): void
    {
        self::assertSame('loan-watch:l1:event:5:0', ProcessRunner::outboxId('loan-watch', 'l1', 'event:5', 0));
        self::assertSame('loan-watch:l1:timer:overdue:abc:2', ProcessRunner::outboxId('loan-watch', 'l1', 'timer:overdue:abc', 2));
    }

    /** Catches a failing timer step that takes over the count of a failing outbox command: two more sends than three. */
    public function testAFailingStepLeavesTheCountOfTheFailingCommand(): void
    {
        $model = Fixtures::model('library');
        $class = Fixtures::load(ProcessSpec::classSource('App\\Process', $model->processManagers[0], $model), 'ProcessTest\\LibraryStep', 'LoanWatchProcess');
        $this->definition = new $class();
        $runner = $this->runner();
        $runner->start();
        $charges = 0;
        $this->bus->onDispatch = static function (array $payload) use (&$charges): void {
            if (isset($payload['loanId'])) {
                $charges++;

                throw new \RuntimeException('the store refuses the fine');
            }
        };
        $this->feed->add('library.loan.loan-opened', ['id' => 'l1', 'copyId' => 'c1', 'readerId' => 'r1', 'remindAt' => self::stampOf($this->at(5)), 'dueAt' => '2027-02-01T00:00:00Z'], $this->at(0));
        $this->feed->add('library.loan.loan-overdue', ['id' => 'l1'], $this->at(1));
        $runner->tick($this->at(2));
        $this->clock += 60_000;
        $runner->tick($this->at(2));
        self::assertSame(2, $charges, implode("\n", $this->log));
        $this->clock += 60_000;
        $this->store->failSaves = 1;
        $runner->tick($this->at(6));
        self::assertSame(2, $charges, 'the remind timer failed and paused the instance: ' . implode("\n", $this->log));
        for ($pass = 0; $pass < 10; $pass++) {
            $this->clock += 60_000;
            $runner->tick($this->at(6));
        }

        self::assertTrue($this->store->load('loan-watch', 'l1')['halted'] ?? false, implode("\n", $this->log));
        self::assertSame(3, $charges, 'the failed timer step between the second and third send counts on its own');
    }

    /** Catches a step count shared by every step: a timer that fails once after another step failed twice halts the instance. */
    public function testAStepCountsOnlyItsOwnFailures(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $instance = $this->store->load('trial-expiry', 'a');
        $name = (string) array_key_first($instance['timers']);
        $this->store->save('trial-expiry', ['stepFailures' => ['step' => 'event:999', 'count' => 2]] + $instance);

        $this->store->failSaves = 1;
        $this->runner->tick($this->at(3));

        $after = $this->store->load('trial-expiry', 'a');
        self::assertFalse($after['halted'], 'a different step starts again at one: ' . implode("\n", $this->log));
        self::assertSame(['step' => 'timer:' . $name . ':' . $instance['timers'][$name]['armingId'], 'count' => 1], $after['stepFailures'] ?? null);
    }

    /** Catches an instance an older release stored without a state field: it reads with the field's default, as a fresh one. */
    public function testAnOlderRecordReadsItsMissingStateFromTheDefaults(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $instance = $this->store->load('trial-expiry', 'a');
        $defaults = $this->definition->initialState('a');
        $field = (string) array_key_first($defaults);
        unset($instance['state'][$field]);
        $this->store->save('trial-expiry', $instance);

        $this->runner->tick($this->at(3));

        $after = $this->store->load('trial-expiry', 'a');
        self::assertArrayHasKey($field, $after['state'], 'the default came back: ' . json_encode($after['state']));
    }

    private static function stampOf(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Catches a transient failure that counts towards the halt, or clears the failures that do. */
    public function testATransientDispatchFailureNeitherCountsNorClearsTheCount(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $real = static fn (): \Throwable => new \RuntimeException('move-to-free-plan answered 500');
        $lost = static fn (): \Throwable => new TransientFailure('move-to-free-plan lost a concurrent write');
        $this->bus->script = [$real(), $real(), $lost(), $lost(), $lost(), $lost(), $real(), null];
        $haltedAfter = null;
        for ($pass = 1; $pass <= 12 && $haltedAfter === null; $pass++) {
            $this->runner->tick($this->at(3));
            $this->clock += 60_000;
            if ($this->store->load('trial-expiry', 'a')['halted']) {
                $haltedAfter = $this->bus->attempts;
            }
        }

        self::assertSame(7, $haltedAfter, 'halted on the third failure that counts: four transient ones between them changed nothing');
    }

    /** Catches a later command of an instance sent while an earlier one still waits. */
    public function testTheCommandsOfOneInstanceGoOutInOrder(): void
    {
        $this->runner->start();
        $command = static fn (string $id): array => ['id' => $id, 'command' => 'move-to-free-plan', 'payload' => ['id' => $id]];
        $this->store->save('trial-expiry', [
            'key' => 'a', 'state' => [], 'timers' => [], 'position' => 0,
            'retired' => false, 'retiredAt' => null, 'outbox' => [$command('first'), $command('second')], 'halted' => false,
        ]);
        $this->bus->script = [new TransientFailure('lost a concurrent write')];
        $this->runner->tick($this->at(1));
        self::assertSame([], $this->bus->sent, 'the second command waits behind the first');
        self::assertSame(1, $this->bus->attempts);

        $this->clock += 60_000;
        $this->runner->tick($this->at(2));
        self::assertSame(['first', 'second'], array_column($this->bus->sent, 2));
    }

    /** Catches a page of waiting instances that is read again on every pass, so the ones after it never go out. */
    public function testInstancesThatWaitDoNotStarveTheOnesAfterThem(): void
    {
        $this->runner->start();
        $count = Budget::READ_AHEAD + 5;
        for ($i = 0; $i < $count; $i++) {
            $this->started(sprintf('t%04d', $i), true);
        }
        $this->runner->tick($this->at(1));
        $this->runner->tick($this->at(1));
        for ($i = 0; $i < Budget::READ_AHEAD; $i++) {
            $this->bus->failFor[sprintf('t%04d', $i)] = new TransientFailure('lost a concurrent write');
        }
        for ($pass = 0; $pass < 4; $pass++) {
            $this->runner->tick($this->at(3));
        }

        $ids = array_column(array_column($this->bus->sent, 1), 'id');
        sort($ids);
        self::assertSame(array_map(static fn (int $i): string => sprintf('t%04d', $i), range(Budget::READ_AHEAD, $count - 1)), $ids, 'the instances behind a full page of waiting ones were sent');
    }

    /** Catches a failed read of the feed that escapes the failure rule: the worker dies and health says nothing. */
    public function testAFeedReadThatFailsIsAnAttemptOfItsSubscription(): void
    {
        $guard = $this->guard();
        $feed = new class() extends MemoryFeedDouble {
        };
        $feed->failure = new \RuntimeException('Unknown event type "trials.account.unheard-of"');
        $runner = $this->runner($guard, null, $feed);
        $runner->start();
        $handler = new FailingHandler(false);
        $handlers = new HandlerRunner($feed, [$handler], $this->store, static function (): void {
        }, $guard);
        $handlers->start();
        for ($pass = 0; $pass < 10; $pass++) {
            $runner->tick($this->at(1));
            $handlers->tick();
            $this->clock += 60_000;
        }

        self::assertSame(6, $feed->reads, 'three attempts per subscription, then no more until a restart');
        foreach (['pm_trial_expiry_1', 'handler_welcome_1'] as $id) {
            self::assertTrue($guard->isHalted($id), $id);
        }
        $status = array_column($guard->statuses(), null, 'id')['pm_trial_expiry_1'];
        self::assertSame(['id' => 'start', 'type' => FailureRule::READ], $status['event'], 'health names the read and the position it read after, "start" before any (blueprint read_after)');
        self::assertSame(3, $status['attempts']);
        self::assertStringContainsString('unheard-of', (string) $status['error']);
    }

    /** Catches a feed that is briefly unreachable halting the subscription instead of being read again. */
    public function testAFeedThatIsUnreachableIsReadAgainUntilItAnswers(): void
    {
        $guard = $this->guard();
        $feed = new class() extends MemoryFeedDouble {
        };
        $feed->failure = new \RuntimeException('SQLSTATE[08006] [7] connection refused');
        $runner = $this->runner($guard, null, $feed);
        $runner->start();
        $feed->add('trials.account.trial-started', ['id' => 'a', 'plan' => 'pro', 'paid' => true], $this->at(0));
        for ($pass = 0; $pass < 8; $pass++) {
            $runner->tick($this->at(1));
            $this->clock += 60_000;
        }
        self::assertFalse($guard->isHalted('pm_trial_expiry_1'));
        self::assertSame('retrying', array_column($guard->statuses(), null, 'id')['pm_trial_expiry_1']['state']);

        $feed->failure = null;
        $runner->tick($this->at(1));
        self::assertNotNull($this->store->load('trial-expiry', 'a'));
        self::assertSame('running', array_column($guard->statuses(), null, 'id')['pm_trial_expiry_1']['state']);
    }

    /** Catches a pass whose failed reaction takes the reactions before it down with it. */
    public function testAFailedReactionUndoesOnlyItselfInThePass(): void
    {
        $this->runner->start();
        $this->started('ok', false);
        $this->started('bad', false);
        $this->store->failKey = 'bad';
        $this->runner->tick($this->at(1));

        self::assertNotNull($this->store->load('trial-expiry', 'ok'), 'the reaction before the failing one stays');
        self::assertSame(0, $this->store->feedPosition('trial-expiry'), 'the feed stays before the failing event');
    }

    /** Catches an event handler that writes its cursor for every event it does not handle. */
    public function testEventsAHandlerSkipsMoveItsCursorOncePerBatch(): void
    {
        $handler = new FailingHandler(false);
        $runner = new HandlerRunner($this->feed, [$handler], $this->store, static function (): void {
        }, $this->guard());
        $runner->start();
        $writes = $this->store->positionWrites;
        for ($i = 0; $i < 30; $i++) {
            $this->feed->add('trials.account.renamed', ['id' => 'x' . $i], $this->at(0));
        }
        $runner->tick();

        self::assertSame(29, $this->store->feedPosition('handler:welcome'));
        self::assertSame(1, $this->store->positionWrites - $writes);
    }

    /** Catches a feed whose saved cursor lags the work done, where a restart then sends a command twice. */
    public function testAFeedHandledAgainFromAnOlderCursorChangesNothing(): void
    {
        $this->runner->start();
        $this->started('a', true);
        $this->runner->tick($this->at(1));
        $this->runner->tick($this->at(3));
        $instance = $this->store->load('trial-expiry', 'a');

        $this->store->rewind('trial-expiry');
        $this->runner->tick($this->at(4));

        self::assertCount(1, $this->bus->sent);
        self::assertSame($instance, $this->store->load('trial-expiry', 'a'));
    }

    /** Catches a redelivered start event that would open a second instance after retirement. */
    public function testARedeliveryNeverRevivesARetiredInstance(): void
    {
        $this->runner->start();
        $this->started('c', false);
        $this->runner->tick($this->at(0));
        $this->store->rewind('trial-expiry');
        $this->runner->tick($this->at(1));

        self::assertTrue($this->store->load('trial-expiry', 'c')['retired']);
        self::assertSame(0, $this->store->load('trial-expiry', 'c')['retiredAt']);
    }
}

final class MemoryFeed implements EventFeed
{
    /** @var list<FeedEvent> */
    public array $events = [];

    /** @param array<string, mixed> $data */
    public function add(string $type, array $data, \DateTimeImmutable $time): void
    {
        $this->events[] = new FeedEvent(count($this->events), $type, $data, $time);
    }

    public function end(): int
    {
        return count($this->events) - 1;
    }

    public function after(int $position, int $limit): array
    {
        return array_slice(array_values(array_filter($this->events, static fn (FeedEvent $e): bool => $e->position > $position)), 0, $limit);
    }

    public function wait(int $milliseconds): void
    {
    }
}

/** A feed whose read can fail, as a store does that is down or holds an event it cannot decode. */
abstract class MemoryFeedDouble implements EventFeed
{
    /** @var list<FeedEvent> */
    public array $events = [];
    public ?\Throwable $failure = null;
    public int $reads = 0;

    /** @param array<string, mixed> $data */
    public function add(string $type, array $data, \DateTimeImmutable $time): void
    {
        $this->events[] = new FeedEvent(count($this->events), $type, $data, $time);
    }

    public function end(): int
    {
        return count($this->events) - 1;
    }

    public function after(int $position, int $limit): array
    {
        $this->reads++;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return array_slice(array_values(array_filter($this->events, static fn (FeedEvent $e): bool => $e->position > $position)), 0, $limit);
    }

    public function wait(int $milliseconds): void
    {
    }
}

final class MemoryStore implements ProcessStore, Cursors, Claims
{
    /** @var array<string, int> */
    private array $positions = [];

    /** @var array<string, string> */
    private array $instances = [];

    public function setup(string $manager): void
    {
    }

    /** The cursors live in the store, so a failed unit undoes its cursor move with its writes. */
    public function position(string $id): ?int
    {
        return $this->positions[$id] ?? null;
    }

    public function advance(string $id, int $position): void
    {
        $this->positionWrites++;
        $this->positions[$id] = max($this->positions[$id] ?? -1, $position);
    }

    public function ensure(string $id, int $start): void
    {
        if (!array_key_exists($id, $this->positions)) {
            $this->positions[$id] = $start >= 0 ? $start : null;
        }
    }

    /** @var array<string, int> */
    public array $claims = [];

    public function claim(string $id, int $position): void
    {
        $this->claims[$id] = $position;
    }

    public function claimed(string $id): ?int
    {
        return $this->claims[$id] ?? null;
    }

    public function unclaim(string $id): void
    {
        unset($this->claims[$id]);
    }

    public function replaying(string $manager, int $limit): array
    {
        return array_values(array_filter(
            array_map(static fn (string $doc): array => json_decode($doc, true), $this->instances),
            static fn (array $i): bool => !empty($i['replay']),
        ));
    }

    public function haltedInstances(string $manager, ?int $cap = self::HALTED_LIST_CAP): array
    {
        $halted = array_values(array_filter(
            array_map(static fn (string $doc): array => json_decode($doc, true), $this->instances),
            static fn (array $i): bool => !empty($i['halted']),
        ));

        return $cap === null ? $halted : array_slice($halted, 0, $cap);
    }

    public int $commits = 0;
    private int $depth = 0;

    /** Like a transaction with savepoints: the outermost unit is one commit, a failed one undoes its own writes. */
    public function atomic(\Closure $work): mixed
    {
        $before = [$this->positions, $this->instances];
        $this->depth++;
        try {
            $result = $work();
        } catch (\Throwable $e) {
            [$this->positions, $this->instances] = $before;

            throw $e;
        } finally {
            $this->depth--;
        }
        if ($this->depth === 0) {
            $this->commits++;
        }

        return $result;
    }

    /** The cursor of a manager's feed, or of a handler's as `handler:<name>`. */
    public function feedPosition(string $manager): ?int
    {
        $id = str_starts_with($manager, 'handler:') ? Failure::subscriptionId('handler', substr($manager, 8)) : ProcessRunner::subscriptionIdOf($manager);

        return $this->positions[$id] ?? null;
    }

    public int $positionWrites = 0;

    /** A cursor saved before the work it covers, as a crash leaves it. */
    public function rewind(string $manager): void
    {
        unset($this->positions[ProcessRunner::subscriptionIdOf($manager)]);
        $this->positions[ProcessRunner::subscriptionIdOf($manager)] = -1;
    }

    public function load(string $manager, string $key): ?array
    {
        return isset($this->instances[$manager . '|' . $key]) ? json_decode($this->instances[$manager . '|' . $key], true) : null;
    }

    public int $failSaves = 0;
    public ?string $failKey = null;
    public int $saveAttempts = 0;
    public ?\Throwable $saveError = null;

    public function save(string $manager, array $instance): void
    {
        $this->writing((string) $instance['key']);
        $this->instances[$manager . '|' . $instance['key']] = (string) json_encode($instance);
    }

    public function stepped(string $manager, array $instance, array $commands, int $eventPosition): bool
    {
        $this->writing((string) $instance['key']);
        $stored = $this->load($manager, (string) $instance['key']);
        $hit = $stored === null || (empty($stored['halted']) && (!isset($stored['position']) || $stored['position'] < $eventPosition));

        return $this->stepOnto($manager, $stored, $instance, $commands, $hit);
    }

    public function fired(string $manager, array $instance, array $commands, int $fromPosition, string $timer, string $armingId): bool
    {
        $this->writing((string) $instance['key']);
        $stored = $this->load($manager, (string) $instance['key']);
        $hit = $stored !== null && empty($stored['halted']) && ($stored['position'] ?? -1) === $fromPosition && ($stored['timers'][$timer]['armingId'] ?? null) === $armingId;

        return $this->stepOnto($manager, $stored, $instance, $commands, $hit);
    }

    public function park(string $manager, string $key, array $entry): void
    {
        $this->writing($key);
        $stored = $this->load($manager, $key);
        if ($stored !== null) {
            $stored['inbox'] = [...array_values(array_filter($stored['inbox'] ?? [], static fn (array $e): bool => (int) $e['position'] !== (int) $entry['position'])), $entry];
            $this->instances[$manager . '|' . $key] = (string) json_encode($stored);
        }
    }

    public function unpark(string $manager, string $key, int $position): void
    {
        $stored = $this->load($manager, $key);
        if ($stored !== null) {
            $stored['inbox'] = array_values(array_filter($stored['inbox'] ?? [], static fn (array $e): bool => (int) $e['position'] !== $position));
            $this->instances[$manager . '|' . $key] = (string) json_encode($stored);
        }
    }

    public function forgive(string $manager, string $key, string $step): void
    {
        $stored = $this->load($manager, $key);
        if ($stored !== null && ($stored['stepFailures']['step'] ?? null) === $step) {
            unset($stored['stepFailures']);
            $this->instances[$manager . '|' . $key] = (string) json_encode($stored);
        }
    }

    /**
     * Like the store's guarded update: the step's own fields set, its new commands appended, the rest kept.
     *
     * @param array<string, mixed>|null $stored
     * @param array<string, mixed> $instance
     * @param list<array<string, mixed>> $commands
     */
    private function stepOnto(string $manager, ?array $stored, array $instance, array $commands, bool $hit): bool
    {
        if (!$hit) {
            return false;
        }
        $record = $stored ?? ['key' => $instance['key'], 'outbox' => [], 'halted' => false, 'inbox' => []];
        foreach (['state', 'position', 'retired', 'retiredAt', 'timers'] as $field) {
            $record[$field] = $instance[$field];
        }
        $record['outbox'] = [...($record['outbox'] ?? []), ...$commands];
        $this->instances[$manager . '|' . $instance['key']] = (string) json_encode($record);

        return true;
    }

    /** The failures a test asks a write to throw. */
    private function writing(string $key): void
    {
        $this->saveAttempts++;
        if ($key === $this->failKey) {
            throw new \RuntimeException('value too long for type character varying(255)');
        }
        if ($this->failSaves > 0) {
            $this->failSaves--;

            throw $this->saveError ?? new \RuntimeException('value too long for type character varying(255)');
        }
    }

    public function counted(string $manager, string $key, string $step, string $counter, int $count, bool $halt, ?array $haltRecord, ?array $inboxEntry, ?array $fallbackDoc = null): bool
    {
        $stored = $this->load($manager, $key) ?? ($fallbackDoc ?? ['key' => $key]);
        $current = $stored[$counter]['count'] ?? null;
        $currentStep = $stored[$counter]['step'] ?? ($stored['failingStep'] ?? null);
        if (($count > 1 && ($current !== $count - 1 || ($counter === 'stepFailures' && $currentStep !== $step))) || ($count === 1 && $current !== null && !($counter === 'stepFailures' && $currentStep !== $step))) {
            return false;
        }
        $stored[$counter] = ['step' => $step, 'count' => $count];
        if ($counter === 'stepFailures') {
            $stored['stepFailures'] = ['step' => $step, 'count' => $count];
        }
        if ($halt) {
            $stored['halted'] = true;
            $stored['haltedBy'] = ['step' => $step, 'command' => $haltRecord['command']['id'] ?? null, 'event' => $haltRecord['event'] ?? null, 'error' => (string) ($haltRecord['error'] ?? 'unknown'), 'attempts' => $count, 'since' => (string) ($haltRecord['since'] ?? '')];
        }
        if ($inboxEntry !== null) {
            $stored['inbox'] = [$inboxEntry, ...($stored['inbox'] ?? [])];
        }
        $this->instances[$manager . '|' . $key] = (string) json_encode($stored);

        return true;
    }

    /** @var list<string> the commands sent() removed, in order */
    public array $sentCommands = [];

    public function sent(string $manager, string $key, string $commandId): void
    {
        $stored = $this->load($manager, $key) ?? [];
        $stored['outbox'] = array_values(array_filter($stored['outbox'] ?? [], static fn (array $c): bool => $c['id'] !== $commandId));
        unset($stored['failures']);
        $this->instances[$manager . '|' . $key] = (string) json_encode($stored);
        $this->sentCommands[] = $commandId;
    }

    /** @var list<int> the page size every read of the due and of the pending instances asked for */
    public array $pages = [];

    public function due(string $manager, string $now, int $limit = PHP_INT_MAX): array
    {
        $this->pages[] = $limit;
        $due = array_values(array_filter(
            array_map(static fn (string $doc): array => json_decode($doc, true), $this->instances),
            static fn (array $i): bool => array_filter($i['timers'], static fn (array $t): bool => $t['due'] <= $now) !== [],
        ));

        return array_slice($due, 0, $limit);
    }

    public function nextDue(string $manager): ?string
    {
        $dues = [];
        foreach ($this->instances as $doc) {
            $instance = json_decode($doc, true);
            if (!($instance['halted'] ?? false)) {
                foreach ($instance['timers'] as $timer) {
                    $dues[] = (string) $timer['due'];
                }
            }
        }

        return $dues === [] ? null : min($dues);
    }

    public function pending(string $manager, int $limit = PHP_INT_MAX, string $after = ''): array
    {
        $this->pages[] = $limit;
        $pending = array_values(array_filter(
            array_map(static fn (string $doc): array => json_decode($doc, true), $this->instances),
            // as the emitted stores index it: a halted instance is not pending
            static fn (array $i): bool => !$i['halted'] && $i['outbox'] !== [] && strcmp((string) $i['key'], $after) > 0,
        ));
        usort($pending, static fn (array $a, array $b): int => strcmp((string) $a['key'], (string) $b['key']));

        return array_slice($pending, 0, $limit);
    }
}

final class RecordingBus implements CommandBus
{
    /** @var list<array{0: string, 1: array<string, mixed>, 2: string}> */
    public array $sent = [];
    public int $failNext = 0;
    public bool $reject = false;
    public int $lostRaces = 0;
    public int $attempts = 0;

    /** @var list<\Throwable|null> what the next dispatches meet, in order: a failure, or null for success */
    public array $script = [];

    /** @var array<string, \Throwable> a failure every command of these instances meets */
    public array $failFor = [];

    /** runs on every dispatch, before it fails or succeeds */
    public ?\Closure $onDispatch = null;

    public function dispatch(string $command, array $payload, string $commandId): void
    {
        $this->attempts++;
        if ($this->onDispatch !== null) {
            ($this->onDispatch)($payload);
        }
        if (isset($this->failFor[(string) ($payload['id'] ?? '')])) {
            throw $this->failFor[(string) $payload['id']];
        }
        if ($this->script !== []) {
            $next = array_shift($this->script);
            if ($next !== null) {
                throw $next;
            }
        }
        if ($this->lostRaces > 0) {
            $this->lostRaces--;

            throw new TransientFailure($command . ' lost a concurrent write');
        }
        if ($this->reject) {
            throw new CommandRejected('409 move-to-free-plan is not allowed while "free"');
        }
        if ($this->failNext > 0) {
            $this->failNext--;

            throw new \RuntimeException('503');
        }
        $this->sent[] = [$command, $payload, $commandId];
    }
}

/** A command's effect is one write to the store, as an emitted application service appends. */
final class WritingBus implements CommandBus
{
    public function __construct(private readonly StoreWrites $writes)
    {
    }

    public function dispatch(string $command, array $payload, string $commandId): void
    {
        $this->writes->write((string) $payload['id']);
    }
}

final class HttpHandler implements HandlerDefinition
{
    public int $runs = 0;

    public function __construct(private readonly string $url)
    {
    }

    public function name(): string
    {
        return 'welcome';
    }

    public function types(): array
    {
        return ['trials.account.trial-started'];
    }

    public function deliversAtMostOnce(): bool
    {
        return false;
    }

    public function handle(array $event): void
    {
        $this->runs++;
        \App\Shared\External\ExternalCall::runEffects([fn () => \App\Shared\External\ExternalCall::send('crm', 'notify', 'POST', $this->url, $event, [], 1, 0.0)]);
    }
}

final class FailingHandler implements HandlerDefinition
{
    /** @var list<string> */
    public array $seen = [];

    public function __construct(private readonly bool $atMostOnce)
    {
    }

    public function name(): string
    {
        return 'welcome';
    }

    public function types(): array
    {
        return ['trials.account.trial-started'];
    }

    public function deliversAtMostOnce(): bool
    {
        return $this->atMostOnce;
    }

    public function handle(array $event): void
    {
        $this->seen[] = (string) $event['id'];

        throw new \App\Shared\External\CallFailed('postbox.send failed after 3 attempt(s): 400');
    }
}

final class KeyedHandler implements HandlerDefinition
{
    /** @var list<string|null> the idempotency key of every call */
    public array $keys = [];

    public function name(): string
    {
        return 'welcome';
    }

    public function types(): array
    {
        return ['trials.account.trial-started'];
    }

    public function deliversAtMostOnce(): bool
    {
        return true;
    }

    public function handle(array $event): void
    {
        $this->keys[] = \App\Shared\External\ExternalCall::key();
    }
}

/** A definition whose step throws for one instance, counting its throws. */
final class FailingStepDefinition implements ProcessDefinition
{
    public int $throws = 0;

    public function __construct(private readonly ProcessDefinition $inner, private readonly string $key, private readonly \Closure $error)
    {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function feedTypes(): array
    {
        return $this->inner->feedTypes();
    }

    public function commandTypes(): array
    {
        return $this->inner->commandTypes();
    }

    public function startsWith(string $event): bool
    {
        return $this->inner->startsWith($event);
    }

    public function correlationField(): string
    {
        return $this->inner->correlationField();
    }

    public function initialState(string $key): array
    {
        return $this->inner->initialState($key);
    }

    public function reacts(string $trigger): bool
    {
        return $this->inner->reacts($trigger);
    }

    public function condition(string $trigger, array $state, ?array $event): bool
    {
        return $this->inner->condition($trigger, $state, $event);
    }

    public function set(string $trigger, array $state, ?array $event): array
    {
        if (($event['id'] ?? null) === $this->key) {
            $this->throws++;

            throw ($this->error)();
        }

        return $this->inner->set($trigger, $state, $event);
    }

    public function cancelTimers(string $trigger): array
    {
        return $this->inner->cancelTimers($trigger);
    }

    public function setTimers(string $trigger): array
    {
        return $this->inner->setTimers($trigger);
    }

    public function due(string $timer, array $state, \DateTimeImmutable $triggerTime): ?\DateTimeImmutable
    {
        return $this->inner->due($timer, $state, $triggerTime);
    }

    public function emit(string $trigger, array $state, ?array $event): array
    {
        return $this->inner->emit($trigger, $state, $event);
    }

    public function ends(array $state): bool
    {
        return $this->inner->ends($state);
    }
}

/** Text whose conversion throws, as a user object stored as an exception message can. */
final class ThrowingText
{
    public function __toString(): string
    {
        throw new \LogicException('the text itself fails');
    }
}

/** An error whose message cannot be read: getMessage() converts the object and throws. */
final class UnreadableError extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('');
        $this->message = new ThrowingText(); // @phpstan-ignore assign.propertyType
    }
}

/** An error whose own errorCode() throws. */
final class RefusingCodeError extends \RuntimeException
{
    public function errorCode(): string
    {
        throw new \LogicException('no code');
    }
}
