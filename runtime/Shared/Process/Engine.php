<?php

declare(strict_types=1);

namespace App\Shared\Process;

use App\Shared\Command\Commands;
use App\Shared\Http\Payload;
use App\Shared\EventStore\StoredEvent;
use App\Shared\Subscription\Again;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureKind;
use App\Shared\Subscription\Job;
use App\Shared\Subscription\Pool;
use App\Shared\Subscription\Runner;
use App\Shared\Subscription\Subscription;
use App\Shared\Subscription\TransientFailure;
use MongoDB\Database;

/**
 * The process managers on the shared runner (1001 M11). An instance has one lane: its feed events, timer firings,
 * dispatches and drained events never interleave, while other instances go on side by side. Methods named `do...` run
 * in a process of the pool; the rest runs in the runner and never waits.
 */
final class Engine
{
    /** Commands in flight at once across all instances, so a burst of due timers cannot flood the write side. */
    public const MAX_DISPATCHES = 8;
    /** Guard misses of one event before it fails as transient: a lost race is retried, never counted. */
    public const COMMIT_RACES = 16;
    /** The net behind the exact wake: the outbox, repaired inboxes and the writes of other workers. */
    public const TICK_MS = 250;
    public const TICK_PAGE = 1000;
    public const MAX_WAKE_MS = 3_600_000;

    private const DRAIN_PAGE = 100;

    private ?Runner $runner = null;
    /** @var array<string, true> the jobs queued and not yet settled, one of a kind per instance */
    private array $queued = [];
    /** @var array<string, array{command: string, attempts: int, notBefore: float}> by lane */
    private array $pauses = [];
    /** @var array<string, string> by manager: the instance after which the next page of owed commands starts */
    private array $owedAfter = [];
    /** @var array<string, string> the earliest due time a wake is set for, by manager */
    private array $wakes = [];
    /** @var array<string, array{at: string, newest: int}> by manager: the timers due at that time may fire once its feed has passed the event that was the newest then */
    private array $marks = [];
    /** @var array<string, array{tries: int, notBefore: float}> by manager, while its mark cannot be read */
    private array $markPauses = [];
    /** @var array<string, true> the managers whose older records are settled */
    private array $settled = [];

    /**
     * @param list<ProcessDefinition> $managers
     * @param \Closure(string, string): void $log level and line
     * @param \Closure(): int $newest the id of the newest stored event, -1 without one
     */
    public function __construct(private readonly array $managers, private readonly Database $database, private readonly Commands $commands, private readonly \Closure $log, private readonly \Closure $newest)
    {
    }

    /**
     * @param \Closure(array<string, mixed>): StoredEvent $check
     * @return list<Subscription>
     */
    public function subscriptions(\Closure $check): array
    {
        return array_map(fn (ProcessDefinition $manager): Subscription => new Subscription(
            Failure::subscriptionId('pm', $manager->name()),
            '/',
            array_keys($manager->feedTypes()),
            fn (array $raw): ?StoredEvent => $this->belongs($manager, $raw) ? $check($raw) : null,
            static fn (StoredEvent $event): ?string => Core::key($manager, $event->payload),
            fn (StoredEvent $event): array|Again|null => $this->handle($manager, (string) Core::key($manager, $event->payload), Core::event($event)),
            fn (StoredEvent $event, mixed $result) => $this->stepped($manager, (string) Core::key($manager, $event->payload), $result),
        ), $this->managers);
    }

    /**
     * Whether an event has an instance, asked before its schema: an older one without a correlation value has none.
     *
     * @param array<string, mixed> $raw
     */
    private function belongs(ProcessDefinition $manager, array $raw): bool
    {
        $event = StoredEvent::fromArray($raw);
        if (Core::key($manager, $event->payload) !== null) {
            return true;
        }
        ($this->log)('warning', sprintf('%s passes over event %s (%s): it has no %s', $manager->name(), $event->id, $event->type, $manager->correlationField()));

        return false;
    }

    public function attach(Runner $runner): void
    {
        $this->runner = $runner;
        foreach ($this->managers as $manager) {
            $runner->every(self::TICK_MS, fn () => $this->scan($manager));
        }
    }

    // ---- in the runner

    private function scan(ProcessDefinition $manager): void
    {
        $name = $manager->name();
        $until = $this->mayFireUntil($name, $this->runner?->reached(Failure::subscriptionId('pm', $name)));
        $this->queue($manager, 'scan', '', ['after' => $this->owedAfter[$name] ?? '', 'settle' => !isset($this->settled[$name]), 'until' => $until], function (mixed $found) use ($manager, $name): void {
            $this->settled[$name] = true;
            $reached = $this->runner?->reached(Failure::subscriptionId('pm', $name));
            if ($this->wantsMark($name, $found, $reached)) {
                $this->queue($manager, 'mark', '', ['reached' => $reached], function (?array $mark) use ($manager, $name): void {
                    $this->marked($name, $mark);
                    if ($this->mayFireUntil($name, $this->runner?->reached(Failure::subscriptionId('pm', $name))) !== null) {
                        $this->scan($manager);
                    }
                });
            }
            foreach ($found['due'] as $instance) {
                $this->queue($manager, 'fire', $instance, ['until' => $found['until']], fn (mixed $result) => $this->stepped($manager, $instance, $result));
            }
            foreach ($found['owed'] as $instance => $command) {
                $this->dispatchLater($manager, (string) $instance, $command);
            }
            $this->owedAfter[$name] = count($found['owed']) < self::TICK_PAGE ? '' : (string) array_key_last($found['owed']);
            foreach ($found['parked'] as $instance) {
                $this->queue($manager, 'drain', $instance, [], fn (mixed $result) => $this->stepped($manager, $instance, $result));
            }
            unset($this->wakes[$name]);
            $this->wake($manager, $found['nextDue']);
        });
    }

    /**
     * Timers that were due at this time may fire: the feed has passed every event that was stored then, so none of them
     * can still cancel one. Null while it has not.
     *
     * @param int|null $reached how far the feed of this process is done, null while it stands
     */
    public function mayFireUntil(string $manager, ?int $reached): ?string
    {
        $mark = $this->marks[$manager] ?? null;

        return $mark !== null && $reached !== null && $reached >= $mark['newest'] ? $mark['at'] : null;
    }

    /**
     * Whether a timer waits and no mark is set. A mark stays until the feed has passed it and its timers were found: one
     * that moved on with the newest event would never be reached under steady traffic.
     *
     * @param array<string, mixed> $found
     * @param int|null $reached how far the feed of this process is done, null while it stands: then nothing tells whether the store is behind it
     */
    public function wantsMark(string $manager, array $found, ?int $reached): bool
    {
        if ($found['until'] !== null && count($found['due']) < self::TICK_PAGE) {
            unset($this->marks[$manager]);
        }

        return $reached !== null && $found['overdue'] && !isset($this->marks[$manager]) && ($this->markPauses[$manager]['notBefore'] ?? 0.0) <= microtime(true) * 1000;
    }

    /** @param array{at: string, newest: int}|null $mark null when the event store did not tell its newest event */
    public function marked(string $manager, ?array $mark): void
    {
        if ($mark !== null) {
            $this->marks[$manager] = $mark;
            unset($this->markPauses[$manager]);

            return;
        }
        $tries = ($this->markPauses[$manager]['tries'] ?? 0) + 1;
        $this->markPauses[$manager] = ['tries' => $tries, 'notBefore' => microtime(true) * 1000 + Failure::delay($tries)];
    }

    /** @param array{owes: bool, nextDue: ?string}|null $result of a step that was written */
    private function stepped(ProcessDefinition $manager, string $instance, ?array $result): void
    {
        if ($result === null) {
            return;
        }
        $this->wake($manager, $result['nextDue']);
        if ($result['owes']) {
            $this->dispatchLater($manager, $instance);
        }
    }

    /** A timer fires at its due time, not at the next poll; a far one is looked at again after an hour. */
    private function wake(ProcessDefinition $manager, ?string $due): void
    {
        $name = $manager->name();
        if ($due === null || (isset($this->wakes[$name]) && $this->wakes[$name] <= $due)) {
            return;
        }
        $this->wakes[$name] = $due;
        $at = (float) (new \DateTimeImmutable($due))->format('U.v') * 1000;
        $this->runner?->at(min($at, microtime(true) * 1000 + self::MAX_WAKE_MS), fn () => $this->scan($manager), 'wake ' . $name);
    }

    /** The outbox is committed with the step, so its commands go out after the feed moved on. */
    private function dispatchLater(ProcessDefinition $manager, string $instance, ?string $command = null): void
    {
        $lane = self::lane($manager, $instance);
        $pause = $this->pauses[$lane] ?? null;
        if ($pause !== null && $command !== null && $pause['command'] !== $command) {
            unset($this->pauses[$lane]);
            $pause = null;
        }
        if ($pause !== null && $pause['notBefore'] > microtime(true) * 1000) {
            return;
        }
        $this->queue($manager, 'dispatch', $instance, [], function (?string $failed) use ($lane): void {
            if ($failed === null) {
                unset($this->pauses[$lane]);

                return;
            }
            $attempts = ($this->pauses[$lane]['command'] ?? null) === $failed ? $this->pauses[$lane]['attempts'] + 1 : 1;
            $this->pauses[$lane] = ['command' => $failed, 'attempts' => $attempts, 'notBefore' => microtime(true) * 1000 + Failure::delay($attempts)];
        });
    }

    /**
     * @param array<string, mixed> $more
     * @param \Closure(mixed): void $done
     */
    private function queue(ProcessDefinition $manager, string $do, string $instance, array $more, \Closure $done): void
    {
        $lane = in_array($do, ['scan', 'mark'], true) ? $do . "\0" . $manager->name() : self::lane($manager, $instance);
        $mark = $do . "\0" . $lane;
        if (isset($this->queued[$mark])) {
            return;
        }
        $this->queued[$mark] = true;
        $this->runner?->queue(new Job(
            $lane,
            ['pm' => $manager->name(), 'do' => $do, 'instance' => $instance] + $more,
            function (bool $ok, mixed $value, ?FailureKind $kind, string $text) use ($mark, $do, $manager, $instance, $done): ?int {
                unset($this->queued[$mark]);
                if ($ok) {
                    $done($value);
                } elseif ($kind !== null) {
                    // one instance that fails holds up no other one; the next tick takes it up again
                    ($this->log)($kind === FailureKind::Transient ? 'warning' : 'error', sprintf('%s %s of %s failed: %s', $manager->name(), $do, $instance, $text));
                }

                return null;
            },
            null,
            $do === 'dispatch' ? fn (): bool => $this->runner?->underWay('dispatch') < self::MAX_DISPATCHES : null,
        ));
    }

    /** The lane the runner gives the feed events of the same instance. */
    private static function lane(ProcessDefinition $manager, string $instance): string
    {
        return Failure::subscriptionId('pm', $manager->name()) . "\0" . $instance;
    }

    // ---- in a process of the pool

    /** @param array<string, mixed> $task */
    public function work(array $task): mixed
    {
        $manager = array_values(array_filter($this->managers, static fn (ProcessDefinition $m): bool => $m->name() === $task['pm']))[0];

        return match ($task['do']) {
            'scan' => $this->tick($manager, $task),
            'mark' => $this->mark($manager, (int) $task['reached']),
            'fire' => $this->fire($manager, (string) $task['instance'], (string) $task['until']),
            'drain' => $this->drain($manager, (string) $task['instance']),
            default => $this->dispatch($manager, (string) $task['instance']),
        };
    }

    /** @param array<string, mixed> $task */
    private function tick(ProcessDefinition $manager, array $task): mixed
    {
        $instances = $this->instances($manager);
        if ($task['settle']) {
            $instances->settleNextDue($manager);
        }

        return $instances->scan(self::TICK_PAGE, (string) $task['after'], $task['until']);
    }

    /**
     * The time first, then the newest event: what is stored in between is waited for too. A store whose newest event the
     * feed is past was restored, and the state of its instances says nothing of it.
     *
     * @return array{at: string, newest: int}|null null when no timer may fire; commands and parked events go on
     */
    private function mark(ProcessDefinition $manager, int $reached): ?array
    {
        $at = Core::stamp(new \DateTimeImmutable());
        try {
            $newest = ($this->newest)();
            if ($newest >= $reached) {
                return ['at' => $at, 'newest' => $newest];
            }
            ($this->log)('warning', sprintf('%s fires no timer, the newest event is %d and its feed has reached %d', $manager->name(), $newest, $reached));

            return null;
        } catch (\Throwable $e) {
            ($this->log)('warning', sprintf('%s fires no timer, the newest event is not known: %s', $manager->name(), Failure::reading($e)[1]));

            return null;
        }
    }

    /**
     * One feed event, applied or parked behind a halt.
     *
     * @param array<string, mixed> $event
     * @return array{owes: bool, nextDue: ?string}|Again|null
     */
    private function handle(ProcessDefinition $manager, string $instance, array $event): array|Again|null
    {
        $outline = $this->instances($manager)->outline($instance);
        if ($outline !== null && ($outline['halted'] || $outline['parked'])) {
            $this->instances($manager)->park($instance, $event);

            return null;
        }

        return $this->apply($manager, $instance, $event);
    }

    /**
     * Applies one event; a failure that is not transient counts on the instance, and the third halts it.
     *
     * @param array<string, mixed> $event
     * @return array{owes: bool, nextDue: ?string}|Again|null
     */
    private function apply(ProcessDefinition $manager, string $instance, array $event): array|Again|null
    {
        $instances = $this->instances($manager);
        $stepId = 'event:' . $event['id'];
        for ($races = 0; $races < self::COMMIT_RACES; $races++) {
            if ($instances->outline($instance)['halted'] ?? false) {
                $instances->park($instance, $event);

                return null;
            }
            try {
                $doc = Core::stored($manager, $instances->find($instance));
                $step = Core::onEvent($manager, $doc, $event);
                $applied = $step === null || $this->commit($manager, $step, ['position' => $event['position']]);
            } catch (\Throwable $e) {
                $failures = $this->failed($manager, $instance, $stepId, ['id' => $event['id'], 'type' => $event['type']], $e, static fn () => $instances->park($instance, $event));

                return $failures === null ? null : new Again(Failure::delay($failures));
            }
            if ($applied) {
                if (($doc['failingStep'] ?? null) === $stepId) {
                    $instances->forgive($instance, $stepId);
                }

                return $step === null ? null : self::told($step['doc']);
            }
        }

        throw new TransientFailure(sprintf('instance %s lost %d commit races in a row on %s', $instance, self::COMMIT_RACES, $event['id']));
    }

    /**
     * Every timer of one instance that was due at `$until`, in the order they are due (0006 section 7).
     *
     * @return array{owes: bool, nextDue: ?string}|null
     */
    private function fire(ProcessDefinition $manager, string $instance, string $until): ?array
    {
        $instances = $this->instances($manager);
        try {
            $doc = Core::stored($manager, $instances->find($instance));
            if ($doc === null || $doc['halted'] !== null || ($doc['parked'] ?? false) === true) {
                return null;
            }
            $due = array_filter($doc['timers'], static fn (array $timer): bool => $timer['due'] <= $until);
            uasort($due, static fn (array $a, array $b): int => strcmp($a['due'], $b['due']));
        } catch (\Throwable $e) {
            $this->failed($manager, $instance, 'timers', null, $e);

            return null;
        }
        foreach ($due as $name => $timer) {
            if (Pool::toldToStop()) {
                break;
            }
            $name = (string) $name;
            $stepId = 'timer:' . $name . ':' . $timer['armingId'];
            try {
                $step = Core::onTimer($manager, $doc, $name, $timer['armingId']);
                // a guard miss means another worker moved the instance: this stale view fires nothing more
                if ($step !== null && !$this->commit($manager, $step, ['position' => $doc['position'], 'timer' => $name, 'armingId' => $timer['armingId']])) {
                    return null;
                }
            } catch (\Throwable $e) {
                $this->failed($manager, $instance, $stepId, ['id' => $timer['armingId'], 'type' => 'timer:' . $name], $e);

                return self::told($doc);
            }
            if (($doc['failingStep'] ?? null) === $stepId) {
                $instances->forgive($instance, $stepId);
            }
            $doc = $step['doc'] ?? $doc;
        }

        return self::told($doc);
    }

    /**
     * The commands an instance owes, in order: one that has to wait holds back the ones behind it.
     *
     * @return string|null the command that failed and is sent again later
     */
    private function dispatch(ProcessDefinition $manager, string $instance): ?string
    {
        $instances = $this->instances($manager);
        $doc = Core::stored($manager, $instances->find($instance));
        if ($doc === null || $doc['halted'] !== null) {
            return null;
        }
        $failures = (int) ($doc['failures'] ?? 0);
        foreach ($doc['outbox'] as $command) {
            if (Pool::toldToStop()) {
                return null;
            }
            try {
                // the command id is the same on every send, so it names what caused the command
                $this->commands->route($command['type'], Payload::of($command['data']), $command['id'], $command['id']);
                ($this->log)('info', sprintf('%s accepted', $command['id']));
            } catch (\Throwable $e) {
                [$kind, $text] = Failure::reading($e);
                if ($kind === FailureKind::Refusal) {
                    // a domain refusal is the answer to the command, so the reaction is done (1002 section 6)
                    ($this->log)('warning', sprintf('%s rejected: %s', $command['id'], $text));
                    $failures = 0;
                    $instances->sent($instance, $command['id']);
                    continue;
                }
                ($this->log)('warning', sprintf('%s will be sent again: %s', $command['id'], $text));
                if ($kind === FailureKind::Transient) {
                    return $command['id'];
                }
                $failures++;
                $fresh = Core::fresh($manager, $instance);
                $this->durably(static fn () => $instances->strike($instance, ['failures' => $failures], $fresh));
                if ($failures < Failure::DETERMINISTIC_ATTEMPTS) {
                    return $command['id'];
                }
                $this->halt($manager, $instance, ['error' => $text, 'command' => ['id' => $command['id'], 'type' => $command['command']], 'event' => null, 'attempts' => $failures]);

                return null;
            }
            $failures = 0;
            $instances->sent($instance, $command['id']);
        }

        return null;
    }

    /**
     * After a repair: the outbox goes out first, then the parked events in feed order.
     *
     * @return array{owes: bool, nextDue: ?string}|Again|null
     */
    private function drain(ProcessDefinition $manager, string $instance): array|Again|null
    {
        $instances = $this->instances($manager);
        $outline = $instances->outline($instance);
        if ($outline === null || $outline['halted'] || $outline['owes']) {
            return null;
        }
        $parked = $instances->parked($instance, self::DRAIN_PAGE);
        if ($parked === []) {
            $instances->inboxIsEmpty($instance);
        }
        $told = null;
        foreach ($parked as $entry => $event) {
            if (Pool::toldToStop()) {
                break;
            }
            $result = $this->apply($manager, $instance, $event);
            // the event that halted stays parked: a retry tries it again, a skip drops it
            if ($result instanceof Again || ($instances->outline($instance)['halted'] ?? false)) {
                return $result instanceof Again ? $result : null;
            }
            $instances->unpark((string) $entry);
            $told = $result ?? $told;
            if ($result['owes'] ?? false) {
                break;
            }
        }

        return $told;
    }

    /**
     * @param array{doc: array<string, mixed>, commands: list<array<string, mixed>>, warnings: list<string>} $step
     * @param array{position: int, timer?: string, armingId?: string} $guard
     */
    private function commit(ProcessDefinition $manager, array $step, array $guard): bool
    {
        foreach ($step['warnings'] as $warning) {
            ($this->log)('warning', sprintf('%s %s: %s', $manager->name(), $step['doc']['_id'], $warning));
        }

        return $this->instances($manager)->commit($step, $guard);
    }

    /**
     * A failure of a step, its read and its commit included. A transient one is the caller's to try again; any other
     * counts on the instance, and leaves it when the store refuses the count too.
     *
     * @param array{id: string, type: string}|null $event
     * @param (\Closure(): void)|null $beforeHalt
     * @return int|null the failures counted; null once the instance halted
     */
    private function failed(ProcessDefinition $manager, string $instance, string $step, ?array $event, \Throwable $error, ?\Closure $beforeHalt = null): ?int
    {
        [$kind, $text] = Failure::reading($error);
        if ($kind === FailureKind::Transient) {
            throw $error;
        }
        $instances = $this->instances($manager);
        try {
            $failures = $instances->failuresOf($instance, $step) + 1;
            $fresh = Core::fresh($manager, $instance);
            $this->durably(static fn () => $instances->strike($instance, ['stepFailures' => $failures, 'failingStep' => $step], $fresh));
            if ($failures < Failure::DETERMINISTIC_ATTEMPTS) {
                ($this->log)('warning', sprintf('%s instance %s failed on %s (%d/%d): %s', $manager->name(), $instance, $step, $failures, Failure::DETERMINISTIC_ATTEMPTS, $text));

                return $failures;
            }
            if ($beforeHalt !== null) {
                $beforeHalt();
            }
            $this->halt($manager, $instance, ['error' => $text, 'command' => null, 'event' => $event, 'attempts' => $failures]);

            return null;
        } catch (\Throwable $unrecorded) {
            throw Failure::isTransient($unrecorded) ? $unrecorded : $error;
        }
    }

    /** @param array{error: string, command: array{id: string, type: string}|null, event: array{id: string, type: string}|null, attempts: int} $halt */
    private function halt(ProcessDefinition $manager, string $instance, array $halt): void
    {
        ($this->log)('critical', sprintf('%s instance %s halted: %s; ops retry-instance %s %s tries it again', $manager->name(), $instance, $halt['error'], Failure::subscriptionId('pm', $manager->name()), $instance));
        $instances = $this->instances($manager);
        $fresh = Core::fresh($manager, $instance);
        $this->durably(static fn () => $instances->haltProcess($instance, $halt, $fresh));
    }

    /** A count or a halt is written through an outage: a lost one would give the step fresh attempts. */
    private function durably(\Closure $write): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $write();

                return;
            } catch (\Throwable $e) {
                if (!Failure::isTransient($e)) {
                    throw $e;
                }
                usleep(Failure::delay($attempt) * 1000);
            }
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @return array{owes: bool, nextDue: ?string}
     */
    private static function told(array $doc): array
    {
        return ['owes' => $doc['outbox'] !== [], 'nextDue' => $doc['nextDue']];
    }

    private function instances(ProcessDefinition $manager): Instances
    {
        return new Instances($this->database, $manager->name());
    }
}
