<?php

declare(strict_types=1);

namespace App\Shared\Process;

use App\Shared\Subscription\Budget;
use App\Shared\Subscription\Cursors;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureRule;
use App\Shared\Subscription\Lanes;
use App\Shared\Subscription\TransientFailure;

/**
 * The process engine (1001 M11): one ordered feed per manager, one instance at a time, one atomic step
 * per reaction, durable timers, and the outbox sent in order through the in-process command bus.
 * An instance's failure count lives in its record, so a restart neither forgets nor lifts a halt;
 * while it is halted its events wait in its inbox, and an operator's repair applies them in order.
 */
final class ProcessRunner
{
    /** @var array<string, array{step: string, tries: int, nextAt: float}> the pause after a failed step, by manager|key */
    private array $pauses = [];

    /** Instances at most that send at once per worker. */
    public const MAX_DISPATCHES = 8;

    /** Reads and reapplications of one event whose guarded commit keeps missing; then a transient failure, never counted. */
    public const COMMIT_RACES = 16;

    private ?Lanes $dispatches = null;

    /** @var array<string, true> instances a slot holds, by manager|key */
    private array $dispatching = [];

    /** @var array<string, string> the key the last pass's commands stopped at, per manager */
    private array $served = [];

    private readonly FailureRule $rule;
    private readonly \Closure $now;

    /**
     * @param list<ProcessDefinition> $managers
     * @param (\Closure(): float)|null $now the clock in milliseconds
     */
    public function __construct(
        private readonly ProcessStore $store,
        private readonly EventFeed $feed,
        private readonly CommandBus $bus,
        private readonly array $managers,
        private readonly Cursors $cursors,
        private readonly ?\Closure $log = null,
        ?FailureRule $rule = null,
        ?\Closure $now = null,
    ) {
        $this->rule = $rule ?? new FailureRule();
        $this->now = $now ?? static fn (): float => microtime(true) * 1000;
    }

    public static function subscriptionId(ProcessDefinition $manager): string
    {
        return self::subscriptionIdOf($manager->name());
    }

    public static function subscriptionIdOf(string $manager): string
    {
        return Failure::subscriptionId('pm', $manager);
    }

    /** A manager deployed into a running system starts at the feed's current end (0006 §4). */
    public function start(): void
    {
        foreach ($this->managers as $manager) {
            $this->store->setup($manager->name());
            $id = self::subscriptionId($manager);
            $this->rule->register($id);
            $this->cursors->ensure($id, $this->feed->end());
        }
    }

    /**
     * How long an idle worker may wait: until the earliest timer of any instance is due, at most $cap
     * (the safety poll), so a timer fires at its due time and not at the next poll.
     */
    public function untilDueMs(int $cap, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $wait = $cap;
        foreach ($this->managers as $manager) {
            $due = $this->store->nextDue($manager->name());
            if ($due !== null) {
                $ms = (int) ceil(((float) (new \DateTimeImmutable($due))->format('U.u') - (float) $now->format('U.u')) * 1000);
                $wait = min($wait, max(0, $ms));
            }
        }

        return $wait;
    }

    /** One pass: repaired inboxes, new events, due timers, then the commands they and earlier passes left. */
    public function tick(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $work = 0;
        foreach ($this->managers as $manager) {
            $id = self::subscriptionId($manager);
            if ($this->rule->isHalted($id) && !$this->rule->repaired($id)) {
                continue;
            }
            $work += $this->store->atomic(function () use ($manager, $now): int {
                $work = 0;
                foreach ($this->store->replaying($manager->name(), Budget::READ_AHEAD) as $instance) {
                    $work += $this->replay($manager, $instance);
                }
                $work += $this->events($manager);
                foreach ($this->store->due($manager->name(), self::stamp($now), Budget::READ_AHEAD) as $instance) {
                    $work += $this->onTimer($manager, $instance, $now);
                }

                // after every reaction of the pass, so its commands can go to the store together
                return $work + $this->send($manager);
            });
        }

        return $work;
    }

    /**
     * The feed is a subscription: a reaction that keeps failing halts its instance (0006 §8) and the
     * feed goes on, but a failure around it (the read, the store) keeps the feed on the event, halting it after 3.
     */
    private function events(ProcessDefinition $manager): int
    {
        $id = self::subscriptionId($manager);
        if (!$this->rule->ready($id)) {
            return 0;
        }
        $start = (int) ($this->cursors->position($id) ?? -1);
        $events = [];
        $read = $this->rule->readOrHalt($id, (string) $start, function () use (&$events, $start): void {
            $events = $this->feed->after($start, Budget::FEED_PAGE);
        });
        if ($read !== FailureRule::DONE) {
            return 0;
        }
        $position = $start;
        $types = $manager->feedTypes();
        $work = 0;
        foreach ($events as $event) {
            $name = $types[$event->type] ?? null;
            if ($name !== null) {
                $stepped = false;
                $outcome = $this->rule->attempt($id, (string) $event->position, $event->type, function () use ($manager, $name, $event, &$stepped): void {
                    $stepped = $this->reaction($manager, $event->decoded(), $name);
                });
                if ($outcome !== FailureRule::DONE || !$stepped) {
                    break; // tried again on a later pass; the feed does not move past it
                }
            }
            $position = $event->position;
            $work++;
        }
        if ($position !== $start) {
            // the cursor moves once per batch: an instance's own position makes a redelivery a no-op
            $this->rule->attempt($id, (string) $position, 'cursor', fn () => $this->cursors->advance($id, $position));
        }

        return $work;
    }

    /**
     * One event's reaction. Its own failure counts against its instance, which halts on the third
     * (0006 §8); any other failure is the feed's. False while it is to be tried again.
     */
    private function reaction(ProcessDefinition $manager, FeedEvent $event, string $name): bool
    {
        $value = $event->data[$manager->correlationField()] ?? null;
        $key = is_scalar($value) ? (string) $value : '';
        if ($key === '') {
            return true; // no correlation value: the event belongs to no instance
        }
        if ($this->waits($manager, $key)) {
            return false;
        }
        $step = 'event:' . $event->position;
        try {
            $this->store->atomic(fn () => $this->onEvent($manager, $name, $event, $key));
            unset($this->pauses[$manager->name() . '|' . $key]);

            return true;
        } catch (ReactionFailed $e) {
            return $this->stumbled($manager, $key, $step, null, $e, $event);
        }
    }

    private function onEvent(ProcessDefinition $manager, string $name, FeedEvent $event, string $key): void
    {
        for ($try = 1; ; $try++) {
            $instance = $this->load($manager, $key);
            if ($instance !== null && (($instance['halted'] ?? false) || ($instance['inbox'] ?? []) !== [])) {
                // a halted instance applies nothing, and a repaired one applies its inbox first: the event waits in order
                if (!in_array($event->position, array_column($instance['inbox'] ?? [], 'position'), true)) {
                    $this->store->park($manager->name(), $key, self::inboxEntry($event, $name));
                }

                return;
            }
            // a guard miss means another writer changed the instance since the read: read it again and reapply
            if ($this->apply($manager, $instance, $name, $event, $key)) {
                return;
            }
            if ($try >= self::COMMIT_RACES) {
                // lost races say nothing against the event: the feed retries it without a count
                throw new TransientFailure(sprintf('%s %s: event %d lost its guarded commit %d times', $manager->name(), $key, $event->position, $try));
            }
        }
    }

    /**
     * @param array<string, mixed>|null $instance
     * @return bool false when the guarded commit missed
     */
    private function apply(ProcessDefinition $manager, ?array $instance, string $name, FeedEvent $event, string $key): bool
    {
        $live = $instance !== null && !$instance['retired'] && !($instance['placeholder'] ?? false);
        if ($live && $event->position <= $instance['position']) {
            return true; // a redelivery of an event already applied
        }
        if (!$live) {
            if (!$manager->startsWith($name)) {
                return true; // no live instance: ignored, not an error
            }
            if ($instance !== null && !($instance['placeholder'] ?? false) && $event->position <= $instance['retiredAt']) {
                return true; // a redelivery never revives a retired instance
            }
            // the stored count of a failing first event is forgiven once it applies
            $instance = self::fresh($manager, $key) + array_intersect_key($instance ?? [], ['inbox' => true, 'stepFailures' => true]);
        }

        return $this->react($manager, $instance, 'event:' . $name, $event->data, $event->time, (string) $event->position, $event->position);
    }

    /**
     * The events a repaired instance kept while it was halted, applied in order; a failure stops it
     * there and counts as usual.
     *
     * @param array<string, mixed> $instance
     */
    private function replay(ProcessDefinition $manager, array $instance): int
    {
        $key = (string) $instance['key'];
        if ($this->waits($manager, $key)) {
            return 0;
        }
        $work = 0;
        while (($instance['inbox'] ?? []) !== []) {
            $entry = $instance['inbox'][0];
            $event = new FeedEvent((int) $entry['position'], (string) $entry['type'], (array) $entry['data'], new \DateTimeImmutable((string) $entry['time']));
            $rest = array_slice($instance['inbox'], 1);
            try {
                $applied = $this->store->atomic(function () use ($manager, $instance, $entry, $event, $key, $rest): bool {
                    if (!$this->apply($manager, ['inbox' => $rest] + $instance, (string) $entry['name'], $event, $key)) {
                        return false;
                    }
                    // an event that changed nothing still leaves the inbox
                    $this->store->unpark($manager->name(), $key, $event->position);

                    return true;
                });
                if (!$applied) {
                    // another writer changed the instance meanwhile: the inbox stays as it is for the next pass
                    return $work;
                }
            } catch (ReactionFailed $e) {
                $this->stumbled($manager, $key, 'event:' . $event->position, null, $e, null);

                return $work;
            }
            unset($this->pauses[$manager->name() . '|' . $key]);
            $instance = $this->load($manager, $key) ?? ['inbox' => []];
            $work++;
        }

        return $work;
    }

    /** @param array<string, mixed> $instance */
    private function onTimer(ProcessDefinition $manager, array $instance, \DateTimeImmutable $now): int
    {
        $work = 0;
        foreach ($instance['timers'] as $timer => $armed) {
            if ($armed['due'] > self::stamp($now) || $this->waits($manager, $instance['key'])) {
                continue;
            }
            $fresh = $this->load($manager, $instance['key']);
            // a firing whose arming id is no longer the armed one does nothing
            if ($fresh === null || $fresh['retired'] || ($fresh['halted'] ?? false) || ($fresh['timers'][$timer]['armingId'] ?? null) !== $armed['armingId']) {
                continue;
            }
            unset($fresh['timers'][$timer]);
            $due = new \DateTimeImmutable($armed['due']);
            try {
                $committed = $this->store->atomic(fn (): bool => $this->react($manager, $fresh, 'timer:' . $timer, null, $due, $armed['armingId'], null, $timer));
                unset($this->pauses[$manager->name() . '|' . $instance['key']]);
            } catch (\Throwable $e) {
                $this->stumbled($manager, $instance['key'], 'timer:' . $timer . ':' . $armed['armingId'], null, $e, null);
                $committed = true;
            }
            if (!$committed) {
                // another writer advanced the instance: this stale view fires nothing more
                break;
            }
            $work++;
        }

        return $work;
    }

    /**
     * Steps 1 to 8 of 0006 §2 for one trigger, saved with the instance in one write.
     *
     * @param array<string, mixed> $instance
     * @param array<string, mixed>|null $event
     */
    private function react(ProcessDefinition $manager, array $instance, string $trigger, ?array $event, \DateTimeImmutable $time, string $triggerId, ?int $position, ?string $timer = null): bool
    {
        $from = (int) $instance['position'];
        if ($position !== null) {
            $instance['position'] = $position;
        }
        $queued = count($instance['outbox'] ?? []);
        try {
            $instance = self::step($manager, $instance, $trigger, $event, $time, $triggerId, $this->log);
        } catch (\Throwable $e) {
            throw new ReactionFailed(Failure::message($e), 0, $e);
        }
        $commands = array_slice($instance['outbox'], $queued);
        $committed = $timer === null
            ? $this->store->stepped($manager->name(), $instance, $commands, (int) $position)
            : $this->store->fired($manager->name(), $instance, $commands, $from, $timer, $triggerId);
        // only a step that went through clears its count; the count of a failed send stays with its command
        $forgiven = (string) ($instance['stepFailures']['step'] ?? '');
        if ($committed && $forgiven !== '') {
            $this->store->forgive($manager->name(), (string) $instance['key'], $forgiven);
        }

        return $committed;
    }

    /**
     * The manager's own part of a reaction, without the store: condition, set, timers, emit, end
     * (the pure core of 1001 M11).
     *
     * @param array<string, mixed> $instance
     * @param array<string, mixed>|null $event
     * @return array<string, mixed>
     */
    public static function step(ProcessDefinition $manager, array $instance, string $trigger, ?array $event, \DateTimeImmutable $time, string $triggerId, ?\Closure $log = null): array
    {
        if ($manager->reacts($trigger) && $manager->condition($trigger, $instance['state'], $event)) {
            $instance['state'] = array_replace($instance['state'], $manager->set($trigger, $instance['state'], $event));
            foreach ($manager->cancelTimers($trigger) as $timer) {
                unset($instance['timers'][$timer]);
            }
            foreach ($manager->setTimers($trigger) as $timer) {
                $due = $manager->due($timer, $instance['state'], $time);
                if ($due === null) {
                    unset($instance['timers'][$timer]);
                    if ($log !== null) {
                        $log(sprintf('%s %s: timer %s not armed, its time is null', $manager->name(), $instance['key'], $timer));
                    }
                    continue;
                }
                // a new arming per trigger, derived like the command id, so a replay arms the same id
                $instance['timers'][$timer] = ['armingId' => self::uuid(sha1($manager->name() . '|' . $instance['key'] . '|' . $triggerId . '|timer:' . $timer, true)), 'due' => self::stamp($due)];
            }
            foreach ($manager->emit($trigger, $instance['state'], $event) as $index => [$command, $payload]) {
                if ($payload !== null) {
                    $instance['outbox'][] = ['id' => self::outboxId($manager->name(), (string) $instance['key'], $triggerId, $index), 'command' => $command, 'type' => $manager->commandTypes()[$command] ?? $command, 'payload' => $payload];
                }
            }
        }
        if (!$instance['retired'] && $manager->ends($instance['state'])) {
            $instance['retired'] = true;
            $instance['retiredAt'] = $instance['position'];
            $instance['timers'] = [];
        }

        return $instance;
    }

    /** The id of an outbox command, the same on every replay of its trigger; it is the command's causation. */
    public static function outboxId(string $manager, string $key, string $trigger, int $index): string
    {
        return $manager . ':' . $key . ':' . $trigger . ':' . $index;
    }

    /**
     * Sends the commands instances hold, round robin from where the last pass stopped. Each command is
     * a write of its own and leaves its outbox only once its write is in.
     */
    private function send(ProcessDefinition $manager): int
    {
        $name = $manager->name();
        $after = $this->served[$name] ?? '';
        $instances = $this->store->pending($name, Budget::READ_AHEAD, $after);
        if ($instances === [] && $after !== '') {
            $after = '';
            $instances = $this->store->pending($name, Budget::READ_AHEAD, '');
        }
        $sent = 0;
        foreach ($instances as $instance) {
            $after = $instance['key'];
            if (($instance['halted'] ?? false) || $this->waits($manager, $instance['key'])) {
                continue;
            }
            if ($this->dispatches === null) {
                $sent += $this->dispatch($manager, $instance);
                continue;
            }
            $slot = $name . '|' . $instance['key'];
            if (!isset($this->dispatching[$slot])) {
                $this->dispatching[$slot] = true;
                $this->dispatches->queue($slot, ['manager' => $name, 'key' => $instance['key']]);
            }
        }
        $sent += $this->collect(0);
        // a short page was the end of the round: the next pass starts over
        $this->served[$name] = count($instances) < Budget::READ_AHEAD && $after === ($instances === [] ? '' : $instances[count($instances) - 1]['key']) ? '' : $after;

        return $sent;
    }

    /**
     * Forks the dispatch slots, before any store connection is open: MAX_DISPATCHES instances send at
     * once, each slot one instance's commands in order (an instance always on the same slot).
     */
    public function forkDispatches(int $count = self::MAX_DISPATCHES): void
    {
        $this->dispatches = Lanes::fork(function (array $task): array {
            $manager = null;
            foreach ($this->managers as $candidate) {
                if ($candidate->name() === $task['manager']) {
                    $manager = $candidate;
                }
            }
            $instance = $manager === null ? null : $this->load($manager, (string) $task['key']);
            $slot = $task['manager'] . '|' . $task['key'];
            $sent = $manager === null || $instance === null || ($instance['halted'] ?? false) ? 0 : $this->dispatch($manager, $instance);

            return ['sent' => $sent, 'pause' => $this->pauses[$slot] ?? null];
        }, $count);
    }

    /** Whether a slot still sends. */
    public function dispatching(): bool
    {
        return $this->dispatching !== [];
    }

    /**
     * Takes what the slots report, waiting up to $timeoutMs for the first: the number of commands sent.
     * A slot's pause after a failed send is what the next pass waits out.
     */
    public function collect(int $timeoutMs): int
    {
        if ($this->dispatches === null || $this->dispatching === []) {
            return 0;
        }
        $sent = 0;
        $this->dispatches->poll($timeoutMs, function (array $message) use (&$sent): void {
            $slot = (string) ($message['task']['manager'] ?? '') . '|' . (string) ($message['task']['key'] ?? '');
            unset($this->dispatching[$slot]);
            $result = (array) ($message['result'] ?? []);
            $sent += (int) ($result['sent'] ?? 0);
            if (is_array($result['pause'] ?? null)) {
                $this->pauses[$slot] = $result['pause'];
            } else {
                unset($this->pauses[$slot]);
            }
        });

        return $sent;
    }

    /**
     * An instance's commands strictly in order, one send each, up to the first that fails.
     *
     * @param array<string, mixed> $instance
     */
    private function dispatch(ProcessDefinition $manager, array $instance): int
    {
        $sent = 0;
        while ($instance['outbox'] !== []) {
            $command = $instance['outbox'][0];
            try {
                $this->bus->dispatch($command['command'], $command['payload'], $command['id']);
            } catch (CommandRejected $e) {
                // a domain refusal is final (1002 section 6): the reaction is done
                $this->log(sprintf('%s %s: %s %s rejected: %s', $manager->name(), $instance['key'], $command['command'], $command['id'], Failure::message($e)));
            } catch (\Throwable $e) {
                $this->stumbled($manager, $instance['key'], 'command:' . $command['id'], $command['id'], $e, null);
                break;
            }
            unset($this->pauses[$manager->name() . '|' . $instance['key']]);
            array_shift($instance['outbox']);
            $this->store->sent($manager->name(), (string) $instance['key'], (string) $command['id']);
            $sent++;
        }

        return $sent;
    }

    /** Whether the instance still waits out the pause after a failed step. */
    private function waits(ProcessDefinition $manager, string $key): bool
    {
        return ($this->pauses[$manager->name() . '|' . $key]['nextAt'] ?? 0.0) > ($this->now)();
    }

    /**
     * A step of an instance failed. A transient failure waits and goes again, as often as it takes,
     * and writes no count; any other counts in the instance's record (created for a failing first
     * event), and the third halts the instance. Nothing after the step goes out meanwhile.
     * True when the instance halted, so the feed may move past the event.
     */
    private function stumbled(ProcessDefinition $manager, string $key, string $step, ?string $command, \Throwable $e, ?FeedEvent $event): bool
    {
        $slot = $manager->name() . '|' . $key;
        $pause = $this->pauses[$slot] ?? null;
        if ($pause === null || $pause['step'] !== $step) {
            $pause = ['step' => $step, 'tries' => 0, 'nextAt' => 0.0];
        }
        $pause['tries']++;
        $transient = Failure::isTransient($e);
        $count = 0;
        $halted = false;
        if (!$transient && $key !== '') {
            $counter = str_starts_with($step, 'command:') ? 'failures' : 'stepFailures';
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $instance = $this->load($manager, $key) ?? self::fresh($manager, $key);
                $count = ($instance[$counter]['step'] ?? null) === $step ? (int) $instance[$counter]['count'] + 1 : 1;
                $halted = $count >= Failure::DETERMINISTIC_ATTEMPTS;
                $haltRecord = null;
                $inboxEntry = null;
                if ($halted) {
                    $instance['haltedBy'] = ['step' => $step, 'command' => $command, 'error' => Failure::describe($e), 'attempts' => $count, 'since' => Failure::now()];
                    $haltRecord = MongoProcessStore::haltRecord($instance);
                    if ($event !== null) {
                        $name = $manager->feedTypes()[$event->type] ?? $event->type;
                        $inboxEntry = self::inboxEntry($event, $name);
                    }
                }
                if ($this->store->counted($manager->name(), $key, $step, $counter, $count, $halted, $haltRecord, $inboxEntry, $instance)) {
                    break;
                }
            }
        }
        if ($halted) {
            unset($this->pauses[$slot]);
            $this->rule->registry()->haltProcess($manager->name(), $key, $command ?? $step, Failure::describe($e), $count);

            return true;
        }
        $delay = Failure::delayMs($pause['tries']);
        $pause['nextAt'] = ($this->now)() + $delay;
        $this->pauses[$slot] = $pause;
        $this->log(sprintf('%s %s: %s failed (%s), again in %dms: %s', $manager->name(), $key, $step, $transient ? 'transient' : 'failure ' . $count . '/' . Failure::DETERMINISTIC_ATTEMPTS, $delay, Failure::describe($e)));

        return false;
    }

    /**
     * A halted instance as /health lists it (family rule D10).
     *
     * @param array<string, mixed> $instance
     * @return array<string, mixed>
     */
    public static function haltedEntry(string $manager, array $instance): array
    {
        $by = (array) ($instance['haltedBy'] ?? []);
        $on = MongoProcessStore::haltedOn($instance);

        $entry = [
            'id' => Failure::subscriptionId('pm', $manager),
            'instance' => (string) ($instance['key'] ?? ''),
            // the outbox entry it could not send; null with the event when it halted on one coming in
            'command' => $on['command'],
            // an older document that knew only that it halted (true, or its error text) reads as 3 attempts
            'error' => (string) ($by['error'] ?? (is_string($instance['halted'] ?? null) ? $instance['halted'] : 'unknown')),
            'attempts' => (int) ($by['attempts'] ?? Failure::DETERMINISTIC_ATTEMPTS),
            'since' => (string) ($by['since'] ?? Failure::now()),
        ];

        return $on['command'] === null && $on['event'] !== null ? $entry + ['event' => $on['event']] : $entry;
    }

    /**
     * A stored instance, its state completed from the defaults where an older release left a field out.
     *
     * @return array<string, mixed>|null
     */
    private function load(ProcessDefinition $manager, string $key): ?array
    {
        $instance = $this->store->load($manager->name(), $key);
        if ($instance !== null && isset($instance['state'])) {
            $instance['state'] = (array) $instance['state'] + $manager->initialState($key);
        }

        return $instance;
    }

    /** @return array<string, mixed> */
    private static function fresh(ProcessDefinition $manager, string $key): array
    {
        return [
            'key' => $key, 'state' => $manager->initialState($key), 'timers' => [], 'position' => MongoProcessStore::NO_POSITION,
            'retired' => false, 'retiredAt' => null, 'outbox' => [], 'halted' => false, 'inbox' => [],
        ];
    }

    /** @return array<string, mixed> */
    private static function inboxEntry(FeedEvent $event, string $name): array
    {
        return ['position' => $event->position, 'type' => $event->type, 'name' => $name, 'data' => $event->data, 'time' => self::stamp($event->time)];
    }

    private function log(string $line): void
    {
        if ($this->log !== null) {
            ($this->log)($line);
        }
    }

    /** UTC, fixed width, so due times compare as text in every store. */
    public static function stamp(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private static function uuid(string $bytes): string
    {
        $hex = bin2hex(substr($bytes, 0, 16));

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
