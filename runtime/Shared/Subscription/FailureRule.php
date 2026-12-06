<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * The one failure rule of every subscription: a transient failure is retried until it passes, any
 * other one DETERMINISTIC_ATTEMPTS times. Then that subscription halts on the event, logged as
 * critical; its cursor stays before the event. The count and the halt are durable (Registry), so a
 * restart neither forgets them nor lifts the halt.
 */
final class FailureRule
{
    public const DONE = 'done';
    public const RETRY = 'retry';
    public const HALTED = SubscriptionState::Halted->value;

    /** What a failed read of the events after the cursor reports as its event type. */
    public const READ = 'read-after';

    /** @var array<string, array{event: array{id: string, type: string}, error: string, tries: int, failures: int, nextAt: float}> by slot: the id for an event, the id plus a NUL for a read */
    private array $trouble = [];

    private readonly Registry $registry;
    private \Closure $now;
    private \Closure $sleep;
    private \Closure $log;

    public function __construct(
        ?Registry $registry = null,
        ?\Closure $log = null,
        ?\Closure $now = null,
        ?\Closure $sleep = null,
    ) {
        $this->log = $log ?? static function (string $level, string $line): void {
            fwrite(STDERR, strtoupper($level) . ' ' . $line . PHP_EOL);
        };
        $this->registry = $registry ?? new Registry(null, $this->log);
        $this->now = $now ?? static fn (): float => microtime(true) * 1000;
        $this->sleep = $sleep ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    public function registry(): Registry
    {
        return $this->registry;
    }

    /** A (re)started process takes over the stored state: a halt stays, a count of real failures goes on. */
    public function register(string $id): void
    {
        unset($this->trouble[$id], $this->trouble[$id . "\0"]);
        $status = $this->registry->register($id);
        if ($status['state'] === SubscriptionState::Retrying->value && is_array($status['event']) && (int) $status['attempts'] > 0) {
            $slot = ($status['event']['type'] ?? '') === self::READ ? $id . "\0" : $id;
            $this->trouble[$slot] = ['event' => $status['event'], 'error' => (string) $status['error'], 'tries' => (int) $status['attempts'], 'failures' => (int) $status['attempts'], 'nextAt' => 0.0];
        }
    }

    public function isHalted(string $id): bool
    {
        return $this->registry->isHalted($id);
    }

    /** Whether an operator lifted the halt since; the subscription then runs again from its cursor. */
    public function repaired(string $id): bool
    {
        if (!$this->registry->refresh($id)) {
            return false;
        }
        unset($this->trouble[$id], $this->trouble[$id . "\0"]);

        return true;
    }

    /** False while the subscription is halted or waits out the pause before its next attempt. */
    public function ready(string $id): bool
    {
        return !$this->isHalted($id) && $this->waitMs($id) === 0;
    }

    /** How long the pause before the next attempt still lasts. */
    public function waitMs(string $id): int
    {
        $nextAt = max($this->trouble[$id]['nextAt'] ?? 0.0, $this->trouble[$id . "\0"]['nextAt'] ?? 0.0);

        return (int) ceil(max(0.0, $nextAt - ($this->now)()));
    }

    /** One attempt at one event, for a caller that cannot wait: it asks ready() before the next. */
    public function attempt(string $id, string $eventId, string $type, \Closure $handle): string
    {
        return $this->step($id, $id, $eventId, $type, $handle);
    }

    /**
     * Reading the events after the cursor is a step under the same rule, counted apart from the events:
     * a read that passes never clears the failures of the event the subscription is stuck on.
     */
    public function readOrHalt(string $id, string $after, \Closure $read): string
    {
        // a read before any cursor is shown as "start", as the family names it
        return $this->step($id, $id . "\0", $after === '-1' ? 'start' : $after, self::READ, $read);
    }

    /**
     * Retries in place until the event is handled (true) or the subscription halted on it (false).
     */
    public function handleOrHalt(string $id, string $eventId, string $type, \Closure $handle, bool $last = true): bool
    {
        while (true) {
            $outcome = $this->step($id, $id, $eventId, $type, $handle, $last);
            if ($outcome !== self::RETRY) {
                return $outcome === self::DONE;
            }
            ($this->sleep)($this->waitMs($id));
        }
    }

    /**
     * As handleOrHalt, for a step that yields a value (decoding an event, finding its lane key).
     *
     * @return array{0: bool, 1: mixed} whether it passed, and the value
     */
    public function valueOrHalt(string $id, string $eventId, string $type, \Closure $value): array
    {
        $result = null;
        // a step before the handling passing says nothing about the event: its count stays
        $done = $this->handleOrHalt($id, $eventId, $type, static function () use ($value, &$result): void {
            $result = $value();
        }, false);

        return [$done, $done ? $result : null];
    }

    /** @return list<array<string, mixed>> */
    public function statuses(): array
    {
        return $this->registry->statuses();
    }

    private function step(string $id, string $slot, string $eventId, string $type, \Closure $handle, bool $last = true): string
    {
        if ($this->isHalted($id)) {
            return self::HALTED;
        }
        if (($this->trouble[$slot]['event']['id'] ?? $eventId) !== $eventId || ($this->trouble[$slot]['event']['type'] ?? $type) !== $type) {
            unset($this->trouble[$slot]);
        }
        try {
            $handle();
        } catch (\Throwable $e) {
            return $this->failed($id, $slot, $eventId, $type, $e);
        }
        if (!$last) {
            return self::DONE;
        }
        $had = isset($this->trouble[$slot]);
        unset($this->trouble[$slot]);
        // what the other slot still retries stays reported
        $left = $this->oldest($id);
        if ($left === null) {
            $this->registry->passed($id);
        } elseif ($had) {
            $this->registry->retrying($id, $left['event'], $left['error'], $left['failures'], (bool) ($left['transient'] ?? false));
        }

        return self::DONE;
    }

    private function failed(string $id, string $slot, string $eventId, string $type, \Throwable $e): string
    {
        $transient = Failure::isTransient($e);
        $event = ['id' => $eventId, 'type' => $type];
        $trouble = $this->trouble[$slot] ?? ['event' => $event, 'error' => '', 'tries' => 0, 'failures' => 0, 'nextAt' => 0.0, 'since' => ($this->now)()];
        $trouble['transient'] = $transient;
        $trouble['tries']++;
        $trouble['error'] = Failure::describe($e);
        // a transient failure neither counts towards the halt nor clears the failures that do
        if (!$transient) {
            $trouble['failures'] = $this->registry->failed($id, $event, $trouble['error'], $trouble['failures']);
        }
        if ($trouble['failures'] >= Failure::DETERMINISTIC_ATTEMPTS) {
            unset($this->trouble[$id], $this->trouble[$id . "\0"]);
            $this->registry->halt($id, $event, $trouble['error'], $trouble['failures']);

            return self::HALTED;
        }
        $delay = Failure::delayMs($trouble['tries']);
        $trouble['nextAt'] = ($this->now)() + $delay;
        $this->trouble[$slot] = $trouble;
        // the step in trouble longest is the one the status names, whichever failed last
        $oldest = $this->oldest($id);
        $this->registry->retrying($id, $oldest['event'], $oldest['error'], $oldest['failures'], (bool) ($oldest['transient'] ?? false));
        ($this->log)('warning', sprintf(
            'Subscription %s retries event %s in %dms (%s): %s',
            $id,
            $eventId,
            $delay,
            $transient ? 'transient' : 'failure ' . $trouble['failures'] . '/' . Failure::DETERMINISTIC_ATTEMPTS,
            $trouble['error'],
        ));

        return self::RETRY;
    }

    /** @return array<string, mixed>|null the trouble of the subscription that began first */
    private function oldest(string $id): ?array
    {
        $all = array_filter([$this->trouble[$id] ?? null, $this->trouble[$id . "\0"] ?? null]);
        usort($all, static fn (array $a, array $b): int => ($a['since'] ?? 0.0) <=> ($b['since'] ?? 0.0));

        return $all[0] ?? null;
    }
}
