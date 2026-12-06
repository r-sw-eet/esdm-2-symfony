<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\Ops\Telemetry;

/**
 * The subscription runner (1001 M8): one ordered event stream fanned out to several subscriptions,
 * each with its own durable cursor and the failure rule. An event of a type the subscription does not
 * take is passed over; decoding it, finding its lane key and handling it are steps under the rule, so
 * a subscription that halts stays before its event and sees nothing after it, while the others go on.
 *
 * With lanes (forked processes, Lanes::IN_FLIGHT) events of different keys run at once, one key in
 * order; the window holds the cursor before the oldest unfinished event and the cursor is saved every
 * SAVE_EVERY_MS over that gap-free prefix, and once on stop. Without lanes one event runs at a time.
 */
final class Fanout
{
    public const IN_FLIGHT = Lanes::IN_FLIGHT;

    /** Handled events at most behind the oldest open one. */
    public const WINDOW = 1024;

    /** How often the cursor follows the gap-free prefix while events run. */
    public const SAVE_EVERY_MS = 100;

    /** How often a halted subscription looks for an operator's repair. */
    public const RELEASE_POLL_MS = 1000;

    private ?Lanes $lanes = null;

    /** @var array<string, array<int, array<string, mixed>>> what each lane reports in trouble, by subscription */
    private array $laneTrouble = [];

    /** The last event id handed out; a reopened stream goes on after it, not after the saved cursor. */
    private ?int $admitted = null;

    private float $savedAt = 0.0;
    private bool $stopping = false;

    /** @var array<string, array{root: string, types: array<string, true>|null, cursor: int, saved: int, decode: \Closure, key: \Closure|null, handle: \Closure, window: Window, lanes: Lanes}> */
    private array $subscriptions = [];

    private readonly \Closure $log;

    /**
     * @param (\Closure(string, string): void)|null $log level and line
     */
    public function __construct(private readonly FailureRule $rule, private readonly Cursors $cursors, ?\Closure $log = null)
    {
        $this->log = $log ?? static function (string $level, string $line): void {
            if ($level === 'debug' && getenv('LOG_LEVEL') !== 'debug') {
                return;
            }
            fwrite(STDERR, strtoupper($level) . ' ' . $line . PHP_EOL);
        };
    }

    /**
     * @param list<string>|null $types the store event types the subscription takes, null for all
     * @param \Closure(mixed): mixed $decode the raw event to what the handler takes; throws for an event it cannot read
     * @param \Closure(mixed): void $handle
     * @param (\Closure(mixed): ?string)|null $key the lane key of a decoded event
     */
    public function add(string $id, string $root, ?array $types, \Closure $decode, \Closure $handle, ?\Closure $key = null): void
    {
        $this->define($id, $root, $types, $decode, $handle, $key);
        $this->start();
    }

    /**
     * As add(), without touching a store: lanes are forked after this and before start().
     *
     * @param list<string>|null $types
     */
    public function define(string $id, string $root, ?array $types, \Closure $decode, \Closure $handle, ?\Closure $key = null): void
    {
        $this->subscriptions[$id] = [
            'root' => $root,
            'types' => $types === null ? null : array_fill_keys($types, true),
            'cursor' => -1,
            'saved' => -1,
            'decode' => $decode,
            'key' => $key,
            'handle' => $handle,
            'window' => new Window(),
            'started' => false,
            // bumped by a repair: results of tasks handed out before it are stale
            'generation' => 0,
            // the last event handed out; a page read again from a lower cursor skips up to it
            'admitted' => -1,
        ];
    }

    /** Takes over each defined subscription's stored state: its status (a halt stays) and its cursor. */
    public function start(): void
    {
        foreach ($this->subscriptions as $id => $subscription) {
            if ($subscription['started']) {
                continue;
            }
            $this->rule->register($id);
            $cursor = $this->cursors->position($id) ?? -1;
            $this->subscriptions[$id] = ['cursor' => $cursor, 'saved' => $cursor, 'admitted' => $cursor, 'started' => true] + $subscription;
        }
    }

    /**
     * Forks the lanes, before any store connection is open. A lane handles one event under a rule of
     * its own; what that rule would write as the status goes to this process, which writes the one
     * status of the subscription, so lanes never overwrite each other.
     *
     * @param \Closure(string, string): void $log
     */
    public function forkLanes(StatusStore $statuses, \Closure $log, int $count = Lanes::IN_FLIGHT): void
    {
        $subscriptions = &$this->subscriptions;
        $rule = null;
        $registered = [];
        // the parent logs the halt when it takes the lane's status over
        $laneLog = static function (string $level, string $line) use ($log): void {
            if ($level !== 'critical') {
                $log($level, $line);
            }
        };
        $this->lanes = Lanes::fork(static function (array $task, \Closure $tell) use (&$subscriptions, &$rule, &$registered, $statuses, $log, $laneLog): bool {
            $id = (string) $task['id'];
            $rule ??= new FailureRule(new Registry(new LaneStatus($statuses, $tell), $laneLog), $log);
            if (($registered[$id] ?? null) !== $task['generation']) {
                // the stored state after a repair, and a stored count of the event it may be handed
                $rule->register($id);
                $registered[$id] = $task['generation'];
            }
            $subscription = $subscriptions[$id];

            return $rule->handleOrHalt($id, (string) $task['event'], (string) $task['type'], static fn () => ($subscription['handle'])(($subscription['decode'])($task['raw'])));
        }, $count);
    }

    /**
     * Follows the stream until a stop signal: reads a page, hands its events to the lanes, saves the
     * cursor every SAVE_EVERY_MS and once on stop. Without lanes, one event at a time.
     *
     * @param object $stream observe(root, after), take(max, waitMs), close()
     */
    public function follow(object $stream): int
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function (): void {
                    $this->stopping = true;
                });
            }
        }
        $open = false;
        while (!$this->stopping) {
            Telemetry::exportIfDue();
            if ($this->repairs()) {
                $open = false;
                $this->admitted = null;
            }
            $this->settle(0);
            $from = $this->from();
            if ($from === null) {
                // halted: it waits for an operator's repair, while the lanes finish what they hold
                $this->settle(self::RELEASE_POLL_MS);
                continue;
            }
            if ($this->full()) {
                $this->settle(self::SAVE_EVERY_MS);
                continue;
            }
            $after = max($from, $this->admitted ?? $from);
            $busy = $this->lanes?->busy() ?? false;
            // the read is a step under the failure rule; every event that arrived meanwhile is the next page
            $burst = $this->read(function () use ($stream, $after, $busy, &$open): array {
                if (!$open) {
                    $stream->observe($this->root(), $after);
                    $open = true;
                }
                $burst = [];
                foreach ($stream->take(Budget::FEED_PAGE, $busy ? self::SAVE_EVERY_MS : Budget::POLL_INTERVAL_MS) as $event) {
                    // only what routes an event is read here; decoding it is a step of the subscription
                    $burst[] = [(int) ($event['id'] ?? -1), (string) ($event['subject'] ?? ''), (string) ($event['type'] ?? ''), $event];
                }

                return $burst;
            });
            if ($burst === null) {
                $stream->close();
                $open = false;
                $this->settle($this->pauseMs());
                continue;
            }
            if ($this->lanes === null) {
                $this->deliverAll($burst);
                continue;
            }
            $this->dispatchAll($burst);
        }
        foreach (array_keys($this->subscriptions) as $id) {
            $this->save($id);
        }
        // the lanes end with the runner
        $this->lanes = null;

        return 0;
    }

    public function isEmpty(): bool
    {
        return $this->subscriptions === [];
    }

    /** The event id to read after (-1 for the start), or null while every subscription is halted. */
    public function from(): ?int
    {
        $cursors = [];
        foreach ($this->subscriptions as $id => $subscription) {
            if (!$this->rule->isHalted($id)) {
                $cursors[] = $subscription['cursor'];
            }
        }

        return $cursors === [] ? null : min($cursors);
    }

    /** The subject to observe: the one root all live subscriptions share, or `/` when they differ. */
    public function root(): string
    {
        $roots = [];
        foreach ($this->subscriptions as $id => $subscription) {
            if (!$this->rule->isHalted($id)) {
                $roots[$subscription['root']] = true;
            }
        }

        return count($roots) === 1 ? (string) array_key_first($roots) : '/';
    }

    public function cursor(string $id): int
    {
        return $this->subscriptions[$id]['cursor'];
    }

    /**
     * Looks for halts an operator lifted (`ops retry`, `ops skip`): such a subscription runs again from
     * its stored cursor. True when one did, so the stream is read again from the lowest cursor.
     */
    public function repairs(): bool
    {
        $resumed = false;
        foreach ($this->subscriptions as $id => $subscription) {
            if ($this->rule->isHalted($id) && $this->rule->repaired($id)) {
                $cursor = $this->cursors->position($id) ?? $subscription['cursor'];
                $this->subscriptions[$id]['cursor'] = $cursor;
                $this->subscriptions[$id]['saved'] = $cursor;
                $this->subscriptions[$id]['window'] = new Window();
                $this->subscriptions[$id]['admitted'] = $cursor;
                $this->subscriptions[$id]['generation']++;
                $this->lanes?->drop(static fn (array $task): bool => $task['id'] === $id);
                ($this->log)('warning', sprintf('Subscription %s was repaired, it goes on after event %d', $id, $cursor));
                $resumed = true;
            }
        }

        return $resumed;
    }

    /**
     * Takes the next burst under the failure rule: a read that fails is a failed step of every live
     * subscription. Null when it failed; pauseMs() is how long the rule waits before the next try.
     *
     * @param \Closure(): list<array{0: int, 1: string, 2: string, 3: mixed}> $take
     * @return list<array{0: int, 1: string, 2: string, 3: mixed}>|null
     */
    public function read(\Closure $take): ?array
    {
        $burst = null;
        $failure = null;
        try {
            $burst = $take();
        } catch (\Throwable $e) {
            $failure = $e;
        }
        foreach ($this->subscriptions as $id => $subscription) {
            if (!$this->rule->isHalted($id)) {
                $this->rule->readOrHalt($id, (string) $subscription['cursor'], $failure === null ? static fn () => null : static fn () => throw $failure);
            }
        }

        return $burst;
    }

    /** The pause before the next read: the longest any live subscription still waits. */
    public function pauseMs(): int
    {
        $pause = 0;
        foreach ($this->subscriptions as $id => $subscription) {
            if (!$this->rule->isHalted($id)) {
                $pause = max($pause, $this->rule->waitMs($id));
            }
        }

        return $pause;
    }

    public function deliver(int $eventId, string $subject, string $type, mixed $event): void
    {
        $this->deliverAll([[$eventId, $subject, $type, $event]]);
    }

    /**
     * A burst of events in stream order, each handled on its own under the failure rule.
     * The durable cursor moves once per burst; an event handled again after a crash is a no-op.
     *
     * @param list<array{0: int, 1: string, 2: string, 3: mixed}> $burst event id, subject, type, event
     */
    public function deliverAll(array $burst): void
    {
        foreach ($this->subscriptions as $id => $subscription) {
            if ($this->rule->isHalted($id)) {
                continue;
            }
            $mine = [];
            foreach ($burst as $entry) {
                if ($entry[0] <= $subscription['cursor'] || !self::accepts($subscription['root'], $entry[1])) {
                    continue;
                }
                if ($subscription['types'] !== null && !isset($subscription['types'][$entry[2]])) {
                    // a type none of its handlers take: passed over, the cursor moves past it in order
                    ($this->log)('debug', sprintf('%s passes over %s %s', $id, $entry[2], $entry[0]));
                    $mine[] = [$entry[0], $entry[1], $entry[2], null];
                    continue;
                }
                $mine[] = $entry;
            }
            $this->each($id, $mine);
            $this->save($id);
        }
    }

    /**
     * A page of events in stream order handed to the lanes: each passes the window, is decoded and
     * keyed here (steps under the rule), and runs on its key's lane.
     *
     * @param list<array{0: int, 1: string, 2: string, 3: mixed}> $burst event id, subject, type, event
     */
    public function dispatchAll(array $burst): void
    {
        foreach ($burst as $entry) {
            $this->admitted = max($this->admitted ?? -1, $entry[0]);
        }
        foreach ($this->subscriptions as $id => $subscription) {
            foreach ($burst as [$eventId, $subject, $type, $raw]) {
                if ($this->rule->isHalted($id)) {
                    break;
                }
                if ($eventId <= max($this->subscriptions[$id]['cursor'], $this->subscriptions[$id]['admitted']) || !self::accepts($subscription['root'], $subject)) {
                    continue;
                }
                $this->subscriptions[$id]['admitted'] = $eventId;
                $ticket = $subscription['window']->admit($eventId);
                if ($subscription['types'] !== null && !isset($subscription['types'][$type])) {
                    // a type none of its handlers take: passed over, the cursor moves past it in order
                    ($this->log)('debug', sprintf('%s passes over %s %s', $id, $type, $eventId));
                    $this->finished($id, $ticket);
                    continue;
                }
                [$decoded, $event] = $this->rule->valueOrHalt($id, (string) $eventId, $type, static fn () => ($subscription['decode'])($raw));
                $key = null;
                if ($decoded && $subscription['key'] !== null) {
                    [$decoded, $key] = $this->rule->valueOrHalt($id, (string) $eventId, $type, static fn () => ($subscription['key'])($event));
                    if ($decoded && $key === null) {
                        $this->finished($id, $ticket); // no lane: the event touches nothing

                        continue;
                    }
                }
                if (!$decoded) {
                    $this->lanes?->drop(static fn (array $task): bool => $task['id'] === $id);
                    break;
                }
                $this->lanes?->queue($id . "\0" . ($key ?? $subject), [
                    'id' => $id, 'ticket' => $ticket, 'generation' => $subscription['generation'],
                    'event' => $eventId, 'type' => $type, 'raw' => $raw,
                ]);
            }
        }
    }

    /**
     * Takes what the lanes report, waiting up to $timeoutMs, and saves the cursors when SAVE_EVERY_MS
     * has passed since the last save.
     */
    public function settle(int $timeoutMs): void
    {
        if ($this->lanes === null) {
            usleep(max(0, $timeoutMs) * 1000);
        } else {
            $this->lanes->poll(max(0, $timeoutMs), function (array $message, int $lane): void {
                if (($message['kind'] ?? '') === 'status') {
                    $this->laneStatus((string) $message['id'], $lane, (array) $message['status']);

                    return;
                }
                $task = (array) ($message['task'] ?? []);
                $id = (string) ($task['id'] ?? '');
                if (!isset($this->subscriptions[$id]) || ($task['generation'] ?? null) !== $this->subscriptions[$id]['generation']) {
                    return; // handed out before a repair: the stream is read again from the cursor
                }
                if ($message['result'] === true) {
                    $this->finished($id, (int) $task['ticket']);
                }
            });
        }
        $now = microtime(true) * 1000;
        if ($now - $this->savedAt >= self::SAVE_EVERY_MS) {
            foreach (array_keys($this->subscriptions) as $id) {
                $this->save($id);
            }
            $this->savedAt = $now;
        }
    }

    /** Whether a live subscription holds WINDOW events behind its oldest open one. */
    public function full(): bool
    {
        foreach ($this->subscriptions as $id => $subscription) {
            if (!$this->rule->isHalted($id) && $subscription['window']->inFlight() >= self::WINDOW) {
                return true;
            }
        }

        return false;
    }

    /**
     * A lane's status for the subscription: a halt halts it (and drops what waits behind it), and while
     * lanes retry, the one in trouble longest is the status shown.
     *
     * @param array<string, mixed> $status
     */
    private function laneStatus(string $id, int $lane, array $status): void
    {
        $registry = $this->rule->registry();
        unset($this->laneTrouble[$id][$lane]);
        if (($status['state'] ?? '') === SubscriptionState::Halted->value && is_array($status['event'] ?? null)) {
            $this->lanes?->drop(static fn (array $task): bool => $task['id'] === $id);
            $registry->hold($id, null);
            $registry->halt($id, $status['event'], (string) ($status['error'] ?? ''), (int) ($status['attempts'] ?? 0));

            return;
        }
        if (($status['state'] ?? '') === SubscriptionState::Retrying->value) {
            $this->laneTrouble[$id][$lane] = $status;
        }
        $trouble = $this->laneTrouble[$id] ?? [];
        usort($trouble, static fn (array $a, array $b): int => strcmp((string) $a['since'], (string) $b['since']));
        $registry->hold($id, $trouble[0] ?? null);
    }

    /**
     * One event at a time, each a write of its own under the failure rule.
     *
     * @param list<array{0: int, 1: string, 2: string, 3: mixed}> $events
     */
    private function each(string $id, array $events): void
    {
        $window = $this->subscriptions[$id]['window'];
        foreach ($events as [$eventId, , $type, $event]) {
            if ($this->rule->isHalted($id)) {
                return;
            }
            $ticket = $window->admit($eventId);
            if ($event !== null && !$this->one($id, $eventId, $type, $event)) {
                return;
            }
            $this->finished($id, $ticket);
        }
    }

    /** Decode, lane key and handler of one event, each a step under the rule. */
    private function one(string $id, int $eventId, string $type, mixed $raw): bool
    {
        $subscription = $this->subscriptions[$id];
        [$decoded, $event] = $this->rule->valueOrHalt($id, (string) $eventId, $type, static fn () => ($subscription['decode'])($raw));
        if (!$decoded) {
            return false;
        }
        $key = null;
        if ($subscription['key'] !== null) {
            [$keyed, $key] = $this->rule->valueOrHalt($id, (string) $eventId, $type, static fn () => ($subscription['key'])($event));
            if (!$keyed) {
                return false;
            }
            if ($key === null) {
                return true; // no lane: the event touches nothing
            }
        }

        return $this->rule->handleOrHalt($id, (string) $eventId, $type, static fn () => ($subscription['handle'])($event));
    }

    /** An event finished: the cursor follows the gap-free prefix of the window. */
    private function finished(string $id, int $ticket): void
    {
        $savable = $this->subscriptions[$id]['window']->done($ticket);
        if ($savable !== null) {
            $this->subscriptions[$id]['cursor'] = $savable;
        }
    }

    /** The durable cursor follows the one in memory, once per burst and as a step under the rule. */
    private function save(string $id): void
    {
        $cursor = $this->subscriptions[$id]['cursor'];
        if ($cursor <= $this->subscriptions[$id]['saved']) {
            return;
        }
        $cursors = $this->cursors;
        if ($this->rule->isHalted($id)) {
            // the events before the halted one are done; a failed write here is made again after the repair
            try {
                $cursors->advance($id, $cursor);
                $this->subscriptions[$id]['saved'] = $cursor;
            } catch (\Throwable $e) {
                ($this->log)('warning', sprintf('Subscription %s: cursor %d not saved, saved with the next burst after the repair: %s', $id, $cursor, Failure::describe($e)));
            }

            return;
        }
        if ($this->rule->handleOrHalt($id, (string) $cursor, 'cursor', static fn () => $cursors->advance($id, $cursor))) {
            $this->subscriptions[$id]['saved'] = $cursor;
        }
    }

    private static function accepts(string $root, string $subject): bool
    {
        return $root === '/' || $subject === $root || str_starts_with($subject, $root . '/');
    }
}
