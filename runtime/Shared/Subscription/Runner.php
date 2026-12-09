<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\EventStore\StoredEvent;
use App\Shared\Ops\LifeSign;
use App\Shared\Ops\Telemetry;

/**
 * The one runner of every projection, policy, process manager feed and outbound handler (1001 M8). Events of one key
 * are handled in order, other keys side by side in the processes of the pool; the cursor moves over the gap-free
 * prefix. The runner itself never waits for a handler, a pause or the feed, so one that stands still holds up nobody.
 */
final class Runner
{
    /** Processes of the pool: as many as one subscription can use at once. */
    public const PROCESSES = self::IN_FLIGHT;

    /** Keys of one subscription in work at once (1002 section 9). */
    public const IN_FLIGHT = 16;
    /** Handled events behind an unfinished one at most: bounds what a crash hands over to be handled again. */
    public const WINDOW = 1024;
    /** The payloads in the window at most; the event that reaches it is still taken in. */
    public const WINDOW_BYTES = 67_108_864;
    /** What runs may take this long to finish when the worker stops. */
    public const STOP_DEADLINE_MS = 8_000;
    public const SAVE_EVERY_MS = 100;
    /** An event without an answer for this long shows as retrying, so a feed that stands still is seen. */
    public const STANDSTILL_MS = 30_000;
    /** How often a halted subscription looks whether `ops retry` or `ops skip` released it. */
    public const RELEASE_POLL_MS = 1000;

    /** @var array<string, Progress> */
    private array $subscriptions = [];
    /** @var array<string, list<Job>> by lane key, the first one is running, waiting or ready */
    private array $lanes = [];
    /** @var array<string, true> the lanes whose first job may start, in turn */
    private array $ready = [];
    /** @var array<string, float> the lanes whose first job waits, until when */
    private array $later = [];
    /** @var array<int, Job> by process of the pool */
    private array $running = [];
    /** @var array<int|string, array{every: int, at: float, do: \Closure(): void}> */
    private array $timers = [];
    private ?float $savePause = null;
    private int $saveTries = 0;
    /** @var array<string, mixed>|null the read the feed works on */
    private ?array $asked = null;
    private float $readAt = 0.0;
    private bool $stopping = false;
    private readonly Registry $registry;

    /**
     * @param list<Subscription> $subscriptions
     * @param \Closure(string, string): void $log level and line
     */
    public function __construct(array $subscriptions, private readonly MongoSubscriptions $store, private readonly \Closure $log)
    {
        $this->registry = new Registry($store, $log);
        foreach ($subscriptions as $subscription) {
            $this->subscriptions[$subscription->id] = new Progress($subscription);
        }
        $this->every(self::SAVE_EVERY_MS, $this->save(...));
        $this->every(self::SAVE_EVERY_MS, $this->showStandstills(...));
    }

    /** @param \Closure(): void $do runs in the runner, so it must not wait */
    public function every(int $ms, \Closure $do): void
    {
        $this->timers[] = ['every' => $ms, 'at' => 0.0, 'do' => $do];
    }

    /** Runs the task once, at a time in ms; a new time replaces the one set before. */
    public function at(?float $time, \Closure $do, string $name): void
    {
        unset($this->timers[$name]);
        if ($time !== null) {
            $this->timers[$name] = ['every' => 0, 'at' => $time, 'do' => $do];
        }
    }

    public function queue(Job $job): void
    {
        $this->lanes[$job->key][] = $job;
        if (count($this->lanes[$job->key]) === 1) {
            $this->ready[$job->key] = true;
        }
    }

    /**
     * Handles one event; runs in a process of the pool.
     *
     * @param array{id: string, event: StoredEvent} $task
     */
    public function work(array $task): mixed
    {
        return ($this->subscriptions[$task['id']]->of->handle)($task['event']);
    }

    /** How many jobs of one kind run now. */
    public function underWay(string $do): int
    {
        return count(array_filter($this->running, static fn (Job $job): bool => ($job->task['do'] ?? null) === $do));
    }

    /** The position up to which this process has handled the feed without a gap; null while it is not `running`. */
    public function reached(string $id): ?int
    {
        $progress = $this->subscriptions[$id];

        return $progress->window === null || $progress->halted() || !$this->registry->isRunning($id) ? null : $progress->window->savable() ?? -1;
    }

    /** Runs until a stop signal. */
    public function run(Pool $pool): void
    {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }
        while (!$this->stopping) {
            $owed = $this->registry->settle();
            $wake = min($this->runTimers(), $owed ?? INF);
            foreach ($this->subscriptions as $progress) {
                $wake = min($wake, $this->advance($progress));
            }
            $this->askFeed($pool);
            $wake = min($wake, $this->start($pool), $this->asked === null ? $this->readAt : INF);
            $ms = (int) ceil(max(0.0, min(1000.0, $wake - self::now())));
            $pool->poll($ms, $this->answered(...), $this->readOrHalt(...));
            Telemetry::exportIfDue();
            LifeSign::give(LifeSign::RUNNER);
        }
        $this->finish($pool);
    }

    /** What runs may finish, and nothing starts any more; then the cursors are saved. */
    private function finish(Pool $pool): void
    {
        $until = self::now() + self::STOP_DEADLINE_MS;
        $pool->stop();
        while ($this->running !== [] && self::now() < $until) {
            $this->registry->settle();
            $pool->poll((int) max(1, min(100, $until - self::now())), $this->answered(...), static fn () => null);
        }
        $this->registry->settle();
        $this->savePause = null;
        $this->save();
    }

    /** @param array<string, mixed> $answer */
    private function answered(int $process, array $answer): void
    {
        $job = $this->running[$process];
        unset($this->running[$process]);
        $this->settled($job, $answer);
    }

    private static function now(): float
    {
        return microtime(true) * 1000;
    }

    private function runTimers(): float
    {
        $next = INF;
        foreach ($this->timers as $name => $timer) {
            if ($timer['at'] <= self::now()) {
                if ($timer['every'] === 0) {
                    unset($this->timers[$name]);
                } else {
                    $this->timers[$name]['at'] = self::now() + $timer['every'];
                }
                $timer['do']();
            }
            $next = min($next, $this->timers[$name]['at'] ?? INF);
        }

        return $next;
    }

    // ---- lanes

    /** Hands the first job of each free lane to a free process; when the next waiting one may start. */
    private function start(Pool $pool): float
    {
        $now = self::now();
        foreach ($this->later as $key => $at) {
            if ($at <= $now || self::isDropped($this->lanes[$key][0])) {
                unset($this->later[$key]);
                $this->ready[$key] = true;
            }
        }
        foreach (array_keys($this->ready) as $key) {
            $key = (string) $key;
            while (($job = $this->lanes[$key][0] ?? null) !== null && self::isDropped($job)) {
                $this->next($key);
                ($job->settled)(false, null, null, '');
            }
            if ($job === null || ($job->free !== null && !($job->free)())) {
                continue;
            }
            $process = $pool->free();
            if ($process === null) {
                break;
            }
            unset($this->ready[$key]);
            $job->startedAt = $now;
            $this->running[$process] = $job;
            $pool->start($process, $job->task);
        }

        return $this->later === [] ? INF : min($this->later);
    }

    /** A job that waits for something is judged once it is free. */
    private static function isDropped(Job $job): bool
    {
        return $job->wanted !== null && ($job->free === null || ($job->free)()) && !($job->wanted)();
    }

    /** @param array<string, mixed> $answer */
    private function settled(Job $job, array $answer): void
    {
        $job->startedAt = null;
        $again = $answer['ok'] && $answer['value'] instanceof Again
            ? $answer['value']->afterMs
            : ($job->settled)($answer['ok'], $answer['value'] ?? null, $answer['kind'] ?? null, $answer['text'] ?? '');
        if ($again === null) {
            $this->next($job->key);
        } else {
            $this->later[$job->key] = self::now() + $again;
        }
    }

    private function next(string $key): void
    {
        unset($this->ready[$key]);
        array_shift($this->lanes[$key]);
        if ($this->lanes[$key] === []) {
            unset($this->lanes[$key]);
        } else {
            $this->ready[$key] = true;
        }
    }

    // ---- the feed

    /** The subscriptions behind the others read first; one whose events wait for their turn does not read. */
    private function askFeed(Pool $pool): void
    {
        $reading = array_filter($this->subscriptions, static fn (Progress $p): bool => $p->reads());
        if ($reading === [] || $this->readAt > self::now() || array_filter(array_keys($reading), $this->registry->owes(...)) === array_keys($reading)) {
            return;
        }
        $subjects = array_unique(array_map(static fn (Progress $p): string => $p->of->subject, array_values($reading)));
        $request = [
            'after' => min(array_map(static fn (Progress $p): int => $p->read ?? -1, $reading)),
            'subject' => count($subjects) === 1 ? $subjects[0] : '/',
            'cursors' => array_map(static fn (Progress $p): array => ['position' => $p->read, 'last' => $p->readLast], $reading),
        ];
        if ($this->asked !== $request) {
            $this->asked = $request;
            $pool->askFeed($request);
        }
    }

    /** @param array<string, mixed> $answer */
    private function readOrHalt(array $answer): void
    {
        $reading = array_filter($this->subscriptions, static fn (Progress $p): bool => $p->reads());
        if (isset($answer['kind']) || isset($answer['refused'])) {
            $this->asked = null;
            foreach (isset($answer['refused']) ? array_intersect_key($reading, $answer['refused']) : $reading as $id => $progress) {
                $progress->readFailed ??= Registry::readAfter($progress->read);
                $progress->readHalted = true;
                $pause = $this->handleOrHalt($id, $progress->readFailed, $answer['kind'] ?? FailureKind::Misconfigured, $answer['text'] ?? $answer['refused'][$id], ++$progress->readTries, static function (bool $halted) use ($progress): void {
                    $progress->readHalted = $halted;
                });
                if ($pause !== null) {
                    $progress->readHalted = false;
                    $this->readAt = max($this->readAt, self::now() + $pause);
                }
            }

            return;
        }
        foreach ($reading as $id => $progress) {
            $this->registry->connected($id);
            $ref = $progress->readFailed ?? Registry::readAfter($progress->read);
            if ($this->registry->isTroubled($id, $ref)) {
                $this->registry->passed($id, $ref);
            }
            $progress->readFailed = null;
            $progress->readTries = 0;
        }
        if (!isset($answer['events'])) {
            return;
        }
        $this->asked = null;
        foreach ($reading as $progress) {
            // it may read again only since this page was asked for, and the page may leave out its events
            if (($progress->read ?? -1) < $answer['after'] || !in_array($answer['subject'], ['/', $progress->of->subject], true)) {
                continue;
            }
            foreach ($answer['events'] as $event) {
                if ((int) $event['id'] > ($progress->read ?? -1)) {
                    $progress->add($event);
                    $progress->readLast = isset($event['hash']) ? ['id' => (string) $event['id'], 'hash' => (string) $event['hash']] : $progress->readLast;
                }
            }
            $progress->read = max($progress->read ?? -1, $answer['last']);
        }
    }

    // ---- one subscription

    /** Takes its next events as far as there is room; when it has to be looked at again without an answer. */
    private function advance(Progress $progress): float
    {
        if ($progress->notBefore > self::now()) {
            return $progress->notBefore;
        }
        $id = $progress->of->id;
        if ($progress->window === null) {
            return $this->begin($progress);
        }
        if ($progress->halted()) {
            if ($this->registry->owes($id)) {
                return INF;
            }
            $progress->drop();
            if ($progress->inFlight > 0 || $progress->window->savable() !== $progress->saved) {
                return INF;
            }
            // what ran is done and saved: it waits for the repair CLI
            $this->registry->forget($id);
            $progress->window = null;
            $progress->waits = true;

            return self::now();
        }
        while ($progress->pending !== [] && ($progress->ticket !== null || !$progress->window->full()) && !$this->registry->owes($id)) {
            $event = $progress->pending[0];
            $handles = $progress->of->handles($event);
            $progress->ticket ??= $progress->window->admit((int) $event['id'], isset($event['hash']) ? (string) $event['hash'] : null, $handles ? (int) ($event['bytes'] ?? 0) : 0);
            if (!$handles) {
                ($this->log)('debug', sprintf('%s passes over %s %s', $id, $event['type'] ?? '', $event['id']));
                $progress->window->done($progress->ticket);
            } elseif (in_array((string) $event['id'], $progress->skipped, true)) {
                ($this->log)('info', sprintf('%s passes over the skipped event %s', $id, $event['id']));
                $progress->window->done($progress->ticket);
            } else {
                $pause = $this->valueOrHalt($progress, $event);
                if ($pause !== null) {
                    return $progress->notBefore = self::now() + $pause;
                }
                if ($progress->decoded === null) {
                    return self::now();
                }
                if (!$this->hasRoom($progress, $progress->decoded[1])) {
                    return INF;
                }
                $this->enqueue($progress, $event, $progress->ticket, ...$progress->decoded);
            }
            $progress->taken();
        }

        return INF;
    }

    /** Takes over what the store holds of the subscription; a halted one is looked at again. */
    private function begin(Progress $progress): float
    {
        $id = $progress->of->id;
        try {
            $stored = $this->registry->register($id);
        } catch (\Throwable $e) {
            if (!Failure::isTransient($e)) {
                throw $e;
            }

            return $progress->notBefore = self::now() + Failure::delay(++$progress->tries);
        }
        $progress->tries = 0;
        if ($stored['halted']) {
            $progress->waits = true;

            return $progress->notBefore = self::now() + self::RELEASE_POLL_MS;
        }
        if ($progress->waits) {
            ($this->log)('info', sprintf('Subscription %s released, it goes on', $id));
        }
        $progress->begin($stored);

        return self::now();
    }

    /** A key in work takes any number of its events; an event of one more key waits for room. */
    private function hasRoom(Progress $progress, ?string $key): bool
    {
        return $key === null || isset($progress->keys[$key]) || count($progress->keys) < self::IN_FLIGHT;
    }

    /**
     * One decoded event, done at once or queued on its lane.
     *
     * @param array<string, mixed> $raw
     */
    private function enqueue(Progress $progress, array $raw, int $ticket, ?StoredEvent $event, ?string $key): void
    {
        $of = $progress->of;
        $ref = self::ref($raw);
        if ($key === null) {
            $this->passed($progress, $ref, $ticket);

            return;
        }
        $progress->inFlight++;
        $progress->keys[$key] = ($progress->keys[$key] ?? 0) + 1;
        $tries = 0;
        $this->queue(new Job(
            $of->id . "\0" . $key,
            ['id' => $of->id, 'event' => $event],
            function (bool $ok, mixed $value, ?FailureKind $kind, string $text) use ($progress, $ref, $ticket, $event, $key, &$tries): ?int {
                if ($kind !== null && !$progress->halted()) {
                    $progress->eventHalted = true;
                    $pause = $this->handleOrHalt($progress->of->id, $ref, $kind, $text, ++$tries, static function (bool $halted) use ($progress, $ticket): void {
                        $progress->eventHalted = $halted;
                        if (!$halted) {
                            $progress->window?->done($ticket);
                        }
                    });
                    if ($pause !== null) {
                        $progress->eventHalted = false;

                        return $pause;
                    }
                } elseif ($kind !== null && $this->registry->owes($progress->of->id)) {
                    // whether the halt of another event stands is not known yet
                    return self::SAVE_EVERY_MS;
                } elseif ($ok) {
                    $this->passed($progress, $ref, $ticket);
                    if ($progress->of->handled !== null) {
                        ($progress->of->handled)($event, $value);
                    }
                }
                $progress->inFlight--;
                if (--$progress->keys[$key] === 0) {
                    unset($progress->keys[$key]);
                }

                return null;
            },
            // after a halt nothing starts: those events stay behind the cursor and come again
            static fn (): bool => !$progress->halted(),
            fn (): bool => !$this->registry->owes($progress->of->id),
        ));
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{id: string, type: string}
     */
    private static function ref(array $raw): array
    {
        return ['id' => (string) $raw['id'], 'type' => (string) ($raw['type'] ?? '')];
    }

    /**
     * Decodes the first pending event and its lane key under the rule of a failed step; it is decoded once.
     *
     * @param array<string, mixed> $raw
     * @return int|null the pause before it is tried again
     */
    private function valueOrHalt(Progress $progress, array $raw): ?int
    {
        if ($progress->decoded !== null) {
            return null;
        }
        try {
            $event = ($progress->of->check)($raw);
            $progress->decoded = [$event, $event === null ? null : ($progress->of->key)($event)];

            return null;
        } catch (\Throwable $e) {
            [$kind, $text] = Failure::reading($e);
            $progress->eventHalted = true;
            $pause = $this->handleOrHalt($progress->of->id, self::ref($raw), $kind, $text, ++$progress->tries, static function (bool $halted) use ($progress, $raw): void {
                $progress->eventHalted = $halted;
                if (!$halted) {
                    $progress->skipped[] = (string) $raw['id'];
                }
            });
            $progress->eventHalted = $pause === null && $progress->eventHalted;

            return $pause;
        }
    }

    /** @param array{id: string, type: string} $ref */
    private function passed(Progress $progress, array $ref, int $ticket): void
    {
        if ($this->registry->isTroubled($progress->of->id, $ref)) {
            $this->registry->passed($progress->of->id, $ref);
        }
        $progress->window?->done($ticket);
    }

    /**
     * A failed step (1002 section 2). A transient failure is retried without end and neither counts nor forgives; any
     * other one counts, and the third halts the subscription.
     *
     * @param array{id: string, type: string} $ref
     * @param \Closure(bool): void $halt whether the halt stands, once it is stored
     * @return int|null the pause before the next attempt; null for a halt
     */
    private function handleOrHalt(string $id, array $ref, FailureKind $kind, string $text, int $tries, \Closure $halt): ?int
    {
        $failures = $this->registry->failuresOf($id, $ref);
        $transient = $kind === FailureKind::Transient;
        if ($transient) {
            $this->registry->retrying($id, $ref, $text, $failures);
        } elseif (++$failures >= Failure::DETERMINISTIC_ATTEMPTS) {
            $this->registry->halt($id, $ref, $text, $failures, $halt);

            return null;
        } else {
            $this->registry->failed($id, $ref, $text, $failures);
        }
        $pause = Failure::delay($tries);
        ($this->log)('warning', sprintf('Subscription %s retries event %s in %dms (%s): %s', $id, $ref['id'], $pause, $transient ? 'transient' : 'failure ' . $failures . '/' . Failure::DETERMINISTIC_ATTEMPTS, $text));

        return $pause;
    }

    private function showStandstills(): void
    {
        foreach ($this->running as $job) {
            $event = $job->task['event'] ?? null;
            if ($event !== null && self::now() - (float) $job->startedAt >= self::STANDSTILL_MS) {
                $this->registry->standstill($job->task['id'], ['id' => $event->id, 'type' => $event->type], sprintf('no progress for %d s', self::STANDSTILL_MS / 1000), (float) $job->startedAt);
            }
        }
    }

    /** The cursors that moved, in one call; a save that fails is made again. */
    private function save(): void
    {
        $moved = [];
        foreach ($this->subscriptions as $id => $progress) {
            $savable = $progress->window?->savable();
            if ($savable !== null && $savable !== $progress->saved) {
                $moved[$id] = [
                    'position' => $savable,
                    'last' => $progress->window?->last(),
                    'passed' => array_values(array_filter($progress->skipped, static fn (string $e): bool => (int) $e <= $savable)),
                ];
            }
        }
        if ($moved === [] || ($this->savePause ?? 0.0) > self::now()) {
            return;
        }
        try {
            $this->store->save($moved);
        } catch (\Throwable $e) {
            $this->savePause = self::now() + Failure::delay(++$this->saveTries);
            ($this->log)('debug', 'cursors not saved yet: ' . Failure::reading($e)[1]);

            return;
        }
        $this->saveTries = 0;
        foreach ($moved as $id => $cursor) {
            $this->subscriptions[$id]->saved = $cursor['position'];
            $this->subscriptions[$id]->skipped = array_values(array_diff($this->subscriptions[$id]->skipped, $cursor['passed']));
        }
    }
}
