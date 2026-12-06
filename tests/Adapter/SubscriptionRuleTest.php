<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventSchema;
use App\Shared\Subscription\Cursors;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureRule;
use App\Shared\Subscription\Fanout;
use App\Shared\Subscription\Registry;
use App\Shared\Subscription\StatusStore;
use App\Shared\Subscription\TransientFailure;
use PHPUnit\Framework\TestCase;

/**
 * The family failure rule every subscription of both targets follows (1002 sections 1, 2, 10, 12, 15),
 * driven through the one runner (1001 M8) over an in-memory status store and cursor.
 */
final class SubscriptionRuleTest extends TestCase
{
    private MemoryStatuses $statuses;
    private MemoryCursors $cursors;
    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->statuses = new MemoryStatuses();
        $this->cursors = new MemoryCursors();
        $this->logged = [];
    }

    private function rule(): FailureRule
    {
        $log = function (string $level, string $line): void {
            $this->logged[] = $level . ' ' . $line;
        };

        return new FailureRule(new Registry($this->statuses, $log), $log, null, static function (int $ms): void {
        });
    }

    /** @return array{0: int, 1: string, 2: string, 3: array<string, mixed>} a stored event as the stream hands it over */
    private static function raw(int $id, string $type, array $payload): array
    {
        return [$id, '/todo/' . $id, $type, [
            'id' => (string) $id, 'subject' => '/todo/' . $id, 'type' => $type, 'time' => '2026-11-30T10:00:00.000Z',
            'data' => ['payload' => $payload, 'nimbusMeta' => ['correlationid' => 'c']],
        ]];
    }

    private const FIELDS = ['todo.todo.added' => ['title' => 'string', 'priority' => 'integer']];

    private static function decode(): \Closure
    {
        return static fn (array $raw) => EventSchema::decode($raw, self::FIELDS);
    }

    /** Catches an event of a type no handler takes passed over without a word: the family logs it at debug level. */
    public function testAnEventOfAnotherTypeIsPassedOverWithADebugLine(): void
    {
        $lines = [];
        $handled = [];
        $fanout = new Fanout($this->rule(), $this->cursors, static function (string $level, string $line) use (&$lines): void {
            $lines[] = $level . ' ' . $line;
        });
        $fanout->add('todos_1', '/todo', ['todo.todo.added'], self::decode(), static function ($event) use (&$handled): void {
            $handled[] = $event->id;
        });

        $fanout->deliverAll([
            self::raw(1, 'todo.todo.renamed', ['title' => 'other']),
            self::raw(2, 'todo.todo.added', ['title' => 'ok', 'priority' => 1]),
        ]);

        self::assertSame(['2'], $handled);
        self::assertContains('debug todos_1 passes over todo.todo.renamed 1', $lines);
    }

    /**
     * Catches a malformed event that is skipped in silence (D7): an event of a type the subscription takes
     * that does not decode is a counted failure, it halts on the third, and the cursor stays before it.
     */
    public function testAnEventThatDoesNotDecodeHaltsTheSubscriptionOnIt(): void
    {
        $handled = [];
        $fanout = new Fanout($this->rule(), $this->cursors);
        $fanout->add('todos_1', '/todo', ['todo.todo.added'], self::decode(), static function ($event) use (&$handled): void {
            $handled[] = $event->id;
        });

        $fanout->deliverAll([
            self::raw(1, 'todo.todo.added', ['title' => 'ok', 'priority' => 1]),
            self::raw(2, 'todo.todo.added', ['title' => 'bad', 'priority' => 'high']),
            self::raw(3, 'todo.todo.added', ['title' => 'after', 'priority' => 2]),
        ]);

        self::assertSame(['1'], $handled, 'nothing after the undecodable event is handled');
        $status = $this->statuses->load('todos_1');
        self::assertSame('halted', $status['state']);
        self::assertSame(['id' => '2', 'type' => 'todo.todo.added'], $status['event']);
        self::assertSame(Failure::DETERMINISTIC_ATTEMPTS, $status['attempts']);
        self::assertStringContainsString('priority is string, the model says integer', (string) $status['error']);
        self::assertSame(1, $this->cursors->position('todos_1'));
    }

    /** Catches a subscription that decodes, or halts on, an event of a type none of its handlers take. */
    public function testAnEventOfATypeItDoesNotTakeIsPassedOver(): void
    {
        $handled = [];
        $fanout = new Fanout($this->rule(), $this->cursors);
        $fanout->add('todos_1', '/todo', ['todo.todo.added'], self::decode(), static function ($event) use (&$handled): void {
            $handled[] = $event->id;
        });

        $fanout->deliverAll([
            self::raw(1, 'todo.todo.renamed', ['title' => ['not', 'a', 'string']]),
            [2, '/todo/2', 'todo.todo.archived', 'not even an event'],
            self::raw(3, 'todo.todo.added', ['title' => 'ok']),
        ]);

        self::assertSame(['3'], $handled);
        self::assertSame('running', $this->statuses->load('todos_1')['state']);
        self::assertSame(3, $this->cursors->position('todos_1'));
    }

    /**
     * Catches a count that adds transient tries to the real failures (halt-counting): two failures, any
     * number of lost races in between, then a third failure halt with attempts 3.
     */
    public function testATransientFailureNeitherCountsNorClearsTheCount(): void
    {
        $rule = $this->rule();
        $outcomes = [new \LogicException('one'), new TransientFailure('lost a race'), new TransientFailure('lost a race'), new \LogicException('two'), new TransientFailure('down'), new \LogicException('three')];
        $handled = $rule->handleOrHalt('loans_1', '7', 'library.loan.loan-opened', static function () use (&$outcomes): void {
            throw array_shift($outcomes);
        });

        self::assertFalse($handled);
        self::assertSame([], $outcomes, 'every try was made');
        $status = $this->statuses->load('loans_1');
        self::assertSame('halted', $status['state']);
        self::assertSame(3, $status['attempts']);
        self::assertStringEndsWith('three', (string) $status['error']);
        self::assertCount(1, array_filter($this->logged, static fn (string $l): bool => str_starts_with($l, 'critical ')));
    }

    /** Catches a status written on every retry of one outage: the store sees it once, then once more when it passes. */
    public function testRetryingIsWrittenOncePerOutage(): void
    {
        $outcomes = array_fill(0, 5, new TransientFailure('store away'));
        $handled = $this->rule()->handleOrHalt('loans_1', '7', 'library.loan.loan-opened', static function () use (&$outcomes): void {
            if ($outcomes !== []) {
                throw array_shift($outcomes);
            }
        });

        self::assertTrue($handled);
        self::assertSame(['retrying', 'running'], $this->statuses->written, 'one retrying write for the outage, one running write when it passed');
    }

    /** Catches a count kept only in memory: a restart between two failures starts the count again. */
    public function testARestartGoesOnWithTheStoredCount(): void
    {
        $fail = static fn () => throw new \LogicException('refused');
        self::assertSame(FailureRule::RETRY, $this->rule()->attempt('fines_1', '9', 'library.fine.fine-charged', $fail));
        self::assertSame(1, $this->statuses->load('fines_1')['attempts']);

        $restarted = $this->rule();
        $restarted->register('fines_1');
        self::assertSame(FailureRule::RETRY, $restarted->attempt('fines_1', '9', 'library.fine.fine-charged', $fail));
        self::assertSame(2, $this->statuses->load('fines_1')['attempts']);

        $again = $this->rule();
        $again->register('fines_1');
        self::assertSame(FailureRule::HALTED, $again->attempt('fines_1', '9', 'library.fine.fine-charged', $fail));
        self::assertSame(3, $this->statuses->load('fines_1')['attempts']);
    }

    /** Catches a halt a restart lifts: only an operator's repair does, and the subscription then goes on. */
    public function testAHaltSurvivesARestartAndAnOperatorRepairLiftsIt(): void
    {
        $rule = $this->rule();
        $rule->handleOrHalt('titles_1', '4', 'library.title.title-cataloged', static fn () => throw new \LogicException('bad'));
        self::assertTrue($rule->isHalted('titles_1'));

        $restarted = $this->rule();
        $restarted->register('titles_1');
        self::assertTrue($restarted->isHalted('titles_1'));
        self::assertSame(FailureRule::HALTED, $restarted->attempt('titles_1', '4', 'library.title.title-cataloged', static function (): void {
        }));

        // `ops retry` clears the stored halt; the running process sees it without a restart
        $stored = $this->statuses->load('titles_1');
        $this->statuses->save(['state' => 'running', 'event' => null, 'error' => null, 'attempts' => 0] + $stored);
        self::assertTrue($restarted->repaired('titles_1'));
        self::assertSame(FailureRule::DONE, $restarted->attempt('titles_1', '4', 'library.title.title-cataloged', static function (): void {
        }));
    }

    /**
     * Catches a read failure that ends the feed or hides from health (1002 section 10): an unreachable
     * store is retrying at the cursor with the type read-after and counts nothing; a refused one counts.
     */
    public function testAReadThatFailsIsRetryingAtTheCursor(): void
    {
        $rule = $this->rule();
        $fanout = new Fanout($rule, $this->cursors);
        $this->cursors->advance('readers_1', 12);
        $fanout->add('readers_1', '/reader', null, static fn ($raw) => $raw, static function (): void {
        });

        self::assertNull($fanout->read(static fn () => throw new \RuntimeException('SQLSTATE[08006] connection refused')));
        $status = $this->statuses->load('readers_1');
        self::assertSame('retrying', $status['state']);
        self::assertSame(['id' => '12', 'type' => FailureRule::READ], $status['event']);
        self::assertSame(0, $status['attempts']);
        self::assertGreaterThan(0, $fanout->pauseMs());

        // a table that is gone is no outage: it counts, and three halt the subscription
        for ($i = 0; $i < Failure::DETERMINISTIC_ATTEMPTS; $i++) {
            $fanout->read(static fn () => throw new \RuntimeException('SQLSTATE[42P01]: Undefined table: relation "eventstore" does not exist'));
        }
        self::assertSame('halted', $this->statuses->load('readers_1')['state']);
        self::assertNull($fanout->from(), 'a halted subscription reads nothing');
    }

    /**
     * Catches a status that names the last step to fail or pass instead of the one still stuck: an event
     * and a read of one subscription are in trouble at once, and either passing leaves the other reported.
     */
    public function testTheStatusNamesTheStepStillStuckNotTheLastOne(): void
    {
        $rule = $this->rule();
        $rule->register('loans_1');
        self::assertSame(FailureRule::RETRY, $rule->attempt('loans_1', '5', 'library.loan.loan-opened', static fn () => throw new \LogicException('refused')));
        self::assertSame(FailureRule::RETRY, $rule->readOrHalt('loans_1', '5', static fn () => throw new TransientFailure('down')));
        self::assertSame(['id' => '5', 'type' => 'library.loan.loan-opened'], $this->statuses->load('loans_1')['event'], 'the later failure does not take over the status');
        self::assertSame(FailureRule::DONE, $rule->readOrHalt('loans_1', '5', static function (): void {
        }));
        $status = $this->statuses->load('loans_1');
        self::assertSame('retrying', $status['state']);
        self::assertSame(['id' => '5', 'type' => 'library.loan.loan-opened'], $status['event']);
        self::assertSame(1, $status['attempts']);

        self::assertSame(FailureRule::RETRY, $rule->readOrHalt('loans_1', '5', static fn () => throw new TransientFailure('down again')));
        self::assertSame(FailureRule::DONE, $rule->attempt('loans_1', '5', 'library.loan.loan-opened', static function (): void {
        }));
        self::assertSame(['id' => '5', 'type' => FailureRule::READ], $this->statuses->load('loans_1')['event'], 'the read is still stuck');

        // a halt wins over every retry, and nothing that passes afterwards clears it
        $rule->handleOrHalt('loans_1', '6', 'library.loan.loan-opened', static fn () => throw new \LogicException('bad'));
        $rule->readOrHalt('loans_1', '6', static function (): void {
        });
        self::assertSame('halted', $this->statuses->load('loans_1')['state']);
        self::assertSame(['id' => '6', 'type' => 'library.loan.loan-opened'], $this->statuses->load('loans_1')['event']);
    }

    /** Catches a halt in one subscription that stops the others on the same stream. */
    public function testAHaltedSubscriptionStopsAloneAndTheOthersGoOn(): void
    {
        $seen = [];
        $fanout = new Fanout($this->rule(), $this->cursors);
        $fanout->add('broken_1', '/todo', null, static fn ($raw) => $raw, static function () {
            throw new \LogicException('always');
        });
        $fanout->add('healthy_1', '/todo', null, static fn ($raw) => $raw, static function ($event) use (&$seen): void {
            $seen[] = $event;
        });

        $fanout->deliverAll([[1, '/todo/1', 'todo.todo.added', 'a'], [2, '/todo/2', 'todo.todo.added', 'b']]);

        self::assertSame(['a', 'b'], $seen);
        self::assertSame('halted', $this->statuses->load('broken_1')['state']);
        self::assertSame(['id' => '1', 'type' => 'todo.todo.added'], $this->statuses->load('broken_1')['event']);
        self::assertSame(-1, $this->cursors->position('broken_1') ?? -1);
        self::assertSame(2, $this->cursors->position('healthy_1'));
    }

    /**
     * Catches a passing step before the handling that forgives the event: with two failures stored by
     * earlier runs, the decode passing must not clear them, so the next failure of the handling halts.
     */
    public function testAPassingDecodeKeepsTheStoredCountOfItsEvent(): void
    {
        $fail = static fn () => throw new \LogicException('crashes');
        foreach ([1, 2] as $run) {
            $rule = $this->rule();
            $rule->register('todos_1');
            $fanout = new Fanout($rule, $this->cursors);
            $fanout->add('todos_1', '/todo', null, static fn ($raw) => $raw, $fail);
            $rule->attempt('todos_1', '7', 'todo.todo.added', $fail);
        }
        self::assertSame(2, $this->statuses->load('todos_1')['attempts']);

        $rule = $this->rule();
        $rule->register('todos_1');
        $fanout = new Fanout($rule, $this->cursors);
        $statuses = $this->statuses;
        $stored = null;
        // the process dies inside the handling, so what is stored when it starts is all the next run finds
        $fanout->add('todos_1', '/todo', ['todo.todo.added'], self::decode(), static function () use ($statuses, &$stored): void {
            $stored ??= $statuses->load('todos_1')['attempts'];

            throw new \LogicException('crashes');
        });
        $fanout->deliverAll([self::raw(7, 'todo.todo.added', ['title' => 'ok', 'priority' => 1])]);

        self::assertSame(2, $stored, 'the decode passing kept the count of earlier runs');
        self::assertSame('halted', $this->statuses->load('todos_1')['state'], 'the decode passed, the handling failed a third time');
        self::assertSame(3, $this->statuses->load('todos_1')['attempts']);
    }

    /** An engine error is not an exception, yet the lane counts it like one and halts on the event after three. */
    public function testAHandlerThatThrowsAnErrorHaltsTheSubscriptionAfterThree(): void
    {
        $fanout = new Fanout($this->rule(), $this->cursors);
        $calls = 0;
        $fanout->add('todos_1', '/todo', null, static fn ($raw) => $raw, static function () use (&$calls): void {
            $calls++;
            throw new \Error('Call to a member function on null');
        });
        $fanout->deliverAll([[0, '/todo/0', 'todo.todo.added', 'a']]);

        self::assertSame(3, $calls);
        $status = $this->statuses->load('todos_1');
        self::assertSame(['halted', 3, '0'], [$status['state'], $status['attempts'], $status['event']['id'] ?? null]);
        self::assertNull($fanout->from(), 'the halted event stays before the cursor');
    }

    /**
     * Catches a repair seen only when the next event arrives: a halted subscription on a quiet stream
     * takes the operator's retry on the loop's next pass, with no event to wake it.
     */
    public function testARepairOnAQuietStreamResumesWithoutANewEvent(): void
    {
        $fanout = new Fanout($this->rule(), $this->cursors);
        $fanout->add('todos_1', '/todo', null, static fn ($raw) => $raw, static fn () => throw new \LogicException('bad'));
        $fanout->deliverAll([[0, '/todo/0', 'todo.todo.added', 'a']]);
        self::assertNull($fanout->from(), 'halted: nothing to read');

        $stored = $this->statuses->load('todos_1');
        $this->statuses->save(['state' => 'running', 'event' => null, 'error' => null, 'attempts' => 0] + $stored);
        self::assertTrue($fanout->repairs());
        self::assertSame(-1, $fanout->from(), 'it reads again from before the event');

        $loop = (string) file_get_contents(dirname(__DIR__, 2) . '/runtime/Shared/Subscription/Fanout.php');
        $repairs = (int) strpos($loop, 'if ($this->repairs()) {');
        $wait = (int) strpos($loop, '$this->settle(self::RELEASE_POLL_MS);', $repairs);
        self::assertGreaterThan(0, $repairs);
        self::assertGreaterThan($repairs, $wait, 'a halted subscription looks for a repair every RELEASE_POLL_MS');
        self::assertSame(1000, Fanout::RELEASE_POLL_MS);
    }

    /**
     * Catches a cursor save that stops for good: a save that fails counts and is made again, and while
     * the subscription runs its stored cursor follows every burst, not only the last one.
     */
    public function testTheStoredCursorFollowsTheBurstsAndAFailedSaveIsMadeAgain(): void
    {
        $cursors = new class () implements Cursors {
            public int $fail = 1;
            /** @var list<int> */
            public array $saved = [];

            public function position(string $id): ?int
            {
                return $this->saved === [] ? null : max($this->saved);
            }

            public function advance(string $id, int $position): void
            {
                if ($this->fail-- > 0) {
                    throw new TransientFailure('read store down');
                }
                $this->saved[] = $position;
            }

            public function ensure(string $id, int $start): void
            {
            }
        };
        $fanout = new Fanout($this->rule(), $cursors);
        $fanout->add('todos_1', '/todo', null, static fn ($raw) => $raw, static function (): void {
        });
        $fanout->deliverAll([[0, '/todo/0', 't', 'a'], [1, '/todo/1', 't', 'b']]);
        $fanout->deliverAll([[2, '/todo/2', 't', 'c']]);

        self::assertSame([1, 2], $cursors->saved, 'the failed save was made again, then each burst saved its end');
        self::assertSame('running', $this->statuses->load('todos_1')['state']);
    }

    /** Catches a later halt that hides the first: a halted subscription runs nothing more, so its status keeps the oldest event. */
    public function testTheFirstHaltStaysTheReportedOne(): void
    {
        $rule = $this->rule();
        $rule->handleOrHalt('todos_1', '3', 'todo.todo.added', static fn () => throw new \LogicException('first'));
        $ran = false;
        self::assertFalse($rule->handleOrHalt('todos_1', '5', 'todo.todo.added', static function () use (&$ran): void {
            $ran = true;

            throw new \LogicException('second');
        }));
        $rule->readOrHalt('todos_1', '5', static fn () => throw new \LogicException('refused'));

        self::assertFalse($ran);
        self::assertSame(['id' => '3', 'type' => 'todo.todo.added'], $this->statuses->load('todos_1')['event']);
        self::assertStringEndsWith('first', (string) $this->statuses->load('todos_1')['error']);
    }

    /**
     * Catches a halted lane that still runs the next queued event of its key: the later event would
     * apply ahead of the halted one, and the key's order breaks once the operator repairs it.
     */
    public function testNoLaterEventOfAHaltedKeyRunsBeforeTheRepair(): void
    {
        $handled = [];
        $poisoned = true;
        $fanout = new Fanout($this->rule(), $this->cursors);
        $fanout->add('todos_1', '/todo', null, static fn ($raw) => $raw, static function ($event) use (&$handled, &$poisoned): void {
            if ($event === 'first' && $poisoned) {
                throw new \LogicException('poison');
            }
            $handled[] = $event;
        }, static fn (): string => '/todo/same');
        $burst = [[1, '/todo/same', 'todo.todo.added', 'first'], [2, '/todo/same', 'todo.todo.added', 'second']];

        for ($attempt = 1; $attempt <= 3 && $fanout->from() !== null; $attempt++) {
            $fanout->deliverAll($burst);
        }
        self::assertNull($fanout->from(), 'halted on the first event');
        self::assertSame([], $handled, 'the queued later event of the key waits for the repair');

        $poisoned = false;
        $stored = $this->statuses->load('todos_1');
        $this->statuses->save(['state' => 'running', 'event' => null, 'error' => null, 'attempts' => 0] + $stored);
        self::assertTrue($fanout->repairs());
        self::assertSame(-1, $fanout->from(), 'it reads again from before the halted event');
        $fanout->deliverAll($burst);
        self::assertSame(['first', 'second'], $handled);
    }

    /** Catches a halt in one lane that skips the earlier event of another lane, which keeps the cursor before work it could do. */
    public function testAHaltInOneLaneStillRunsTheEarlierEventOfAnotherLane(): void
    {
        $handled = [];
        $fanout = new Fanout($this->rule(), $this->cursors);
        $fanout->add('todos_1', '/todo', null, static fn ($raw) => $raw, static function ($event) use (&$handled): void {
            if ($event === 'b2') {
                throw new \LogicException('poison');
            }
            $handled[] = $event;
        }, static fn (string $event): string => '/todo/' . $event[0]);
        $burst = [[1, '/todo/a', 'todo.todo.added', 'a1'], [2, '/todo/b', 'todo.todo.added', 'b2'], [3, '/todo/a', 'todo.todo.added', 'a3']];

        for ($attempt = 1; $attempt <= 3 && $fanout->from() !== null; $attempt++) {
            $fanout->deliverAll($burst);
        }
        self::assertNull($fanout->from(), 'lane b halted on event 2');
        self::assertSame(['a1'], array_values(array_unique($handled)), 'lane a ran its event 1, and nothing after the halt');
        self::assertSame(1, $this->cursors->position('todos_1'), 'the cursor saves 1, just before the halt');
    }

    /**
     * Catches a cursor saved past an event still in flight: with two lanes, the later event finishing
     * first moves nothing, and the cursor jumps over both once the earlier one is done.
     */
    public function testTheCursorMovesOverTheGapFreePrefixOfTheWindowOnly(): void
    {
        $window = new \App\Shared\Subscription\Window();
        $first = $window->admit(10);
        $second = $window->admit(11);
        self::assertNull($window->done($second), 'the later lane finished first');
        self::assertSame(1 + 1, $window->inFlight());
        self::assertSame(11, $window->done($first));
        self::assertSame(0, $window->inFlight());
    }

    /**
     * Catches a configuration error on a feed read after boot retried as an outage: a dropped database or
     * table, a refused credential or token is misconfigured, and the subscription halts at the third read.
     */
    public function testAConfigurationErrorOnAFeedReadAfterBootHaltsAtThree(): void
    {
        $errors = [
            '3D000' => new \PDOException('SQLSTATE[3D000] [7] FATAL:  database "app" does not exist'),
            '42P01' => new \PDOException('SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "eventstore" does not exist'),
            '28P01' => new \PDOException('SQLSTATE[08006] [7] FATAL:  password authentication failed for user "app"'),
            'esdb-401' => new \RuntimeException('Observe stream ended (401 Unauthorized)', 401),
            'esdb-403' => new \RuntimeException('Observe stream ended (403 Forbidden)', 403),
        ];
        foreach ($errors as $name => $error) {
            self::assertSame(Failure::MISCONFIGURED, Failure::classify($error), $name);
            $this->setUp();
            $fanout = new Fanout($this->rule(), $this->cursors);
            $fanout->add('readers_1', '/reader', null, static fn ($raw) => $raw, static function (): void {
            });
            for ($read = 1; $read <= Failure::DETERMINISTIC_ATTEMPTS; $read++) {
                self::assertSame($read === 1 ? 'running' : 'retrying', $this->statuses->load('readers_1')['state'], $name . ' read ' . $read);
                $fanout->read(static fn () => throw $error);
            }
            $status = $this->statuses->load('readers_1');
            self::assertSame(['halted', 3, FailureRule::READ], [$status['state'], $status['attempts'], $status['event']['type']], $name);
        }
    }

    /** Catches a classification by status alone: a configuration error is never transient, an outage is. */
    public function testOnlyLostRacesAndUnreachableStoresAreTransient(): void
    {
        self::assertTrue(Failure::isTransient(new TransientFailure('lost')));
        self::assertTrue(Failure::isTransient(new \RuntimeException('SQLSTATE[08006] connection refused')));
        self::assertTrue(Failure::isTransient(new \RuntimeException('SQLSTATE[40P01] deadlock detected')));
        self::assertFalse(Failure::isTransient(new \RuntimeException('SQLSTATE[42703]: Undefined column')));
        self::assertFalse(Failure::isTransient(new \RuntimeException('SQLSTATE[28P01] password authentication failed')));
        self::assertFalse(Failure::isTransient(new \RuntimeException('Failed to write events, schema conflict: bad data', 409)));
        self::assertFalse(Failure::isTransient(new \RuntimeException('Failed to read events, unauthorized', 401)));
        self::assertTrue(Failure::isConfiguration(new \RuntimeException('could not translate host name "db"'), true));
        self::assertFalse(Failure::isConfiguration(new \RuntimeException('could not translate host name "db"')));
    }

    /** Catches store answers judged otherwise than nimbus: PG 53300, the MongoDB transient codes and retry labels, MongoDB 13 and 18 by code. */
    public function testStoreCodesAndLabelsAreJudgedAsTheFamilyDoes(): void
    {
        if (!class_exists('MongoDB\\Driver\\Exception\\ServerException')) {
            eval('namespace MongoDB\\Driver\\Exception; class ServerException extends \\RuntimeException {}');
        }
        if (!class_exists('MongoDB\\Driver\\Exception\\LabelledStandIn')) {
            eval('namespace MongoDB\\Driver\\Exception; final class LabelledStandIn extends \\RuntimeException { public array $labels = []; public function hasErrorLabel(string $label): bool { return in_array($label, $this->labels, true); } }');
        }
        self::assertTrue(Failure::isTransient(new \RuntimeException('SQLSTATE[53300]: Too many connections: sorry, too many clients already')), '53300');
        foreach ([6, 7, 89, 91, 189, 9001, 10107, 11600, 11602, 13435, 13436] as $code) {
            self::assertTrue(Failure::isTransient(new \MongoDB\Driver\Exception\ServerException('x', $code)), (string) $code);
        }
        foreach (['RetryableWriteError', 'TransientTransactionError', 'ResetPool', 'PoolRequstedRetry'] as $label) {
            $error = new \MongoDB\Driver\Exception\LabelledStandIn('x', 2);
            $error->labels = [$label];
            self::assertTrue(Failure::isTransient($error), $label);
        }
        foreach ([13, 18] as $code) {
            self::assertSame(Failure::MISCONFIGURED, Failure::classify(new \MongoDB\Driver\Exception\ServerException('x', $code)), (string) $code);
        }
        self::assertFalse(Failure::isTransient(new \MongoDB\Driver\Exception\ServerException('x', 2)), 'BadValue counts');
        self::assertFalse(Failure::isTransient(new \RuntimeException('x', 6)), 'a code of another library is no MongoDB code');
    }

    /** Catches a read-store index of the same name the boot retries for ever: MongoDB 68, 85 and 86 exit 78. */
    public function testAMongoIndexConflictIsAConfigurationError(): void
    {
        if (!class_exists('MongoDB\\Driver\\Exception\\ServerException')) {
            eval('namespace MongoDB\\Driver\\Exception; class ServerException extends \\RuntimeException {}');
        }
        foreach ([68 => 'IndexAlreadyExists', 85 => 'IndexOptionsConflict', 86 => 'IndexKeySpecsConflict'] as $code => $name) {
            $error = new \MongoDB\Driver\Exception\ServerException($name, $code);
            self::assertTrue(Failure::isConfiguration($error), $name);
            self::assertSame(Failure::MISCONFIGURED, Failure::classify($error, false), $name);
        }
    }

    /**
     * Catches a boot that waits for ever on a schema it cannot create: a name the schema holds as
     * something else is a configuration error, and the worker sets up its read side under the probe.
     */
    public function testASchemaTheAppCannotCreateEndsTheBoot(): void
    {
        foreach (['42P07' => 'relation "eventstore_subject_idx" already exists', '42710' => 'constraint "eventstore_pkey" for relation "eventstore" already exists'] as $state => $text) {
            self::assertSame(Failure::MISCONFIGURED, Failure::classify(new \PDOException('SQLSTATE[' . $state . ']: Duplicate object: 7 ERROR:  ' . $text), false), (string) $state);
        }
        foreach (['pg', 'esdb'] as $target) {
            $worker = \Esdm\Generator\Tests\Extensions\Fixtures::files('library', $target)['src/Shared/Console/WorkerCommand.php'];
            $probe = (int) strpos($worker, "Boot::probe(['the read store\\'s setup'");
            self::assertGreaterThan(0, $probe, $target);
            self::assertGreaterThan($probe, (int) strpos($worker, '$projector->setup();'), $target . ': the index setup runs inside the probe');
            self::assertGreaterThan((int) strpos($worker, '$projector->setup();'), (int) strpos($worker, 'return Boot::MISCONFIGURED;'), $target);
        }
    }

    /**
     * Catches a boot that waits for ever on a store host that does not resolve: inside a compose network
     * the lookup answers "temporary failure", which at boot is a misconfiguration all the same.
     */
    public function testAStoreHostThatDoesNotResolveIsMisconfiguredAtBootOnEveryStore(): void
    {
        // the messages of PDO, the MongoDB driver and the HTTP stream for host w3-no-such-store in a compose network
        $lookups = [
            new \PDOException('SQLSTATE[08006] [7] could not translate host name "w3-no-such-store" to address: Temporary failure in name resolution'),
            new \RuntimeException("No suitable servers found (`serverSelectionTryOnce` set): [Failed to resolve 'w3-no-such-store']. Topology type: Single"),
            new \RuntimeException('file_get_contents(http://w3-no-such-store:3000/api/v1/ping): Failed to open stream: php_network_getaddresses: getaddrinfo for w3-no-such-store failed: Temporary failure in name resolution'),
            new \RuntimeException('cURL error 6: Could not resolve host: w3-no-such-store'),
        ];
        foreach ($lookups as $error) {
            self::assertSame(Failure::MISCONFIGURED, Failure::classify($error, false), $error->getMessage());
            self::assertSame(Failure::TRANSIENT, Failure::classify($error), 'after boot: ' . $error->getMessage());
        }
    }
}

final class MemoryStatuses implements StatusStore
{
    /** @var array<string, array<string, mixed>> */
    private array $statuses = [];

    /** @var list<string> the state of every write, in order */
    public array $written = [];

    public function save(array $status): void
    {
        $this->statuses[$status['id']] = $status;
        $this->written[] = (string) $status['state'];
    }

    public function load(string $id): ?array
    {
        return $this->statuses[$id] ?? null;
    }

    public function all(): array
    {
        return array_values($this->statuses);
    }
}

final class MemoryCursors implements Cursors
{
    /** @var array<string, int|null> */
    private array $positions = [];

    public function position(string $id): ?int
    {
        return $this->positions[$id] ?? null;
    }

    public function advance(string $id, int $position): void
    {
        $this->positions[$id] = max($this->positions[$id] ?? -1, $position);
    }

    public function ensure(string $id, int $start): void
    {
        if (!array_key_exists($id, $this->positions)) {
            $this->positions[$id] = $start >= 0 ? $start : null;
        }
    }
}
