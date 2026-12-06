<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * The state of every subscription a process runs (1002 section 3), written through to the status
 * store: a halt and its count survive a restart, and only an operator's repair clears a halt.
 */
final class Registry
{
    /** @var array<string, array<string, mixed>> */
    private array $statuses = [];

    /** @var array<string, array<string, mixed>> the process instances this process halted, by process|instance */
    private array $processes = [];

    /** @var array<string, bool> whether the last status of a subscription reached the store */
    private array $stored = [];

    private readonly \Closure $log;

    /** @var array<string, array<string, mixed>> lane trouble by subscription (Fanout with lanes) */
    private array $held = [];

    /** @var array<string, bool> */
    private array $shownHeld = [];

    public function __construct(private readonly ?StatusStore $store = null, ?\Closure $log = null)
    {
        $this->log = $log ?? static function (string $level, string $line): void {
            fwrite(STDERR, strtoupper($level) . ' ' . $line . PHP_EOL);
        };
    }

    /** Takes over what the store holds for the subscription: a halt stays, a count goes on. */
    public function register(string $id): array
    {
        $stored = null;
        try {
            $stored = $this->store?->load($id);
        } catch (\Throwable $e) {
            ($this->log)('warning', sprintf('Subscription %s: status not read, it starts as running: %s', $id, $e->getMessage()));
        }
        $this->statuses[$id] = $stored !== null && in_array($stored['state'] ?? null, [SubscriptionState::Retrying->value, SubscriptionState::Halted->value], true)
            ? self::entry($id, (string) $stored['state'], $stored['event'] ?? null, $stored['error'] ?? null, (int) ($stored['attempts'] ?? 0), (string) ($stored['since'] ?? Failure::now()), $stored['transientSince'] ?? null)
            : self::entry($id, SubscriptionState::Running->value, null, null, 0, Failure::now(), null);
        if ($stored === null || ($stored['state'] ?? null) === SubscriptionState::Running->value) {
            $this->write($this->statuses[$id]);
        }

        return $this->statuses[$id];
    }

    public function isHalted(string $id): bool
    {
        return ($this->statuses[$id]['state'] ?? '') === SubscriptionState::Halted->value;
    }

    /** @return array<string, mixed>|null */
    public function status(string $id): ?array
    {
        return $this->statuses[$id] ?? null;
    }

    /**
     * What lanes of this subscription still retry (the one in trouble longest), or null when none does:
     * a step this process passes does not clear it, and it is shown while nothing older is.
     *
     * @param array<string, mixed>|null $status
     */
    public function hold(string $id, ?array $status): void
    {
        if ($status === null) {
            unset($this->held[$id]);
            if (($this->shownHeld[$id] ?? false) && !$this->isHalted($id)) {
                unset($this->shownHeld[$id]);
                $this->set(self::entry($id, SubscriptionState::Running->value, null, null, 0, Failure::now(), null));
            }

            return;
        }
        $this->held[$id] = $status;
        if (!$this->isHalted($id)) {
            $this->showHeld($id);
        }
    }

    private function showHeld(string $id): void
    {
        $held = $this->held[$id];
        $this->retrying($id, (array) $held['event'], (string) ($held['error'] ?? ''), (int) ($held['attempts'] ?? 0), ($held['transientSince'] ?? null) !== null);
        $this->shownHeld[$id] = true;
    }

    /**
     * A failure is retried. A transient one leaves the count as it is.
     *
     * @param array{id: string, type: string} $event
     */
    public function retrying(string $id, array $event, string $error, int $attempts, bool $transient): void
    {
        unset($this->shownHeld[$id]);
        $before = $this->statuses[$id] ?? null;
        $sameTrouble = ($before['state'] ?? null) === SubscriptionState::Retrying->value && ($before['event'] ?? null) == $event;
        $since = $sameTrouble ? (string) $before['since'] : Failure::now();
        $transientSince = $transient ? ($sameTrouble && ($before['transientSince'] ?? null) !== null ? $before['transientSince'] : Failure::now()) : null;
        $entry = self::entry($id, SubscriptionState::Retrying->value, $event, $error, $attempts, $since, $transientSince);
        // one write per outage: a retry that changes nothing shown is not written again
        if ($sameTrouble && ($this->stored[$id] ?? false) && (int) $before['attempts'] === $attempts && ($before['transientSince'] === null) === ($transientSince === null)) {
            $this->statuses[$id] = $entry;

            return;
        }
        $this->set($entry);
    }

    /**
     * A counted failure of one event: the count goes on from the stored one when the store names the
     * same event, so a restart never starts it again. It returns the count after this failure.
     *
     * @param array{id: string, type: string} $event
     */
    public function failed(string $id, array $event, string $error, int $counted = 0): int
    {
        $stored = $this->statuses[$id] ?? null;
        $before = ($stored['state'] ?? null) === SubscriptionState::Retrying->value && ($stored['event'] ?? null) == $event ? (int) $stored['attempts'] : 0;

        return max($before, $counted) + 1;
    }

    /**
     * An instance of a process halted on a command or an event (0006 section 8); its record holds the
     * halt, this logs it once at critical level and lists it for the process's own status.
     */
    public function haltProcess(string $process, string $instance, string $ref, string $error, int $attempts): void
    {
        $this->processes[$process . '|' . $instance] = ['id' => Failure::subscriptionId('pm', $process), 'instance' => $instance, 'command' => $ref, 'error' => $error, 'attempts' => $attempts, 'since' => Failure::now()];
        ($this->log)('critical', sprintf('Process %s instance %s halted on %s after %d attempts; repair it with `ops retry-instance %s %s`: %s', $process, $instance, $ref, $attempts, Failure::subscriptionId('pm', $process), $instance, $error));
    }

    /** @return list<array<string, mixed>> */
    public function haltedProcesses(): array
    {
        return array_values($this->processes);
    }

    /** An operator's repair of an instance lifts it from the list. */
    public function processRepaired(string $process, string $instance): void
    {
        unset($this->processes[$process . '|' . $instance]);
    }

    /**
     * The entries retrying on an unreachable store for longer than DEGRADED_AFTER (1002 section 10).
     *
     * @param list<array<string, mixed>> $statuses
     * @return list<array{id: string, since: string, error: string}>
     */
    public static function degraded(array $statuses, float $nowMs): array
    {
        $degraded = [];
        foreach ($statuses as $status) {
            if (($status['state'] ?? null) !== SubscriptionState::Retrying->value || !is_string($status['transientSince'] ?? null)) {
                continue;
            }
            $since = strtotime((string) $status['transientSince']);
            if ($since !== false && $nowMs - $since * 1000 >= Failure::DEGRADED_AFTER_MS) {
                $degraded[] = ['id' => (string) $status['id'], 'since' => (string) $status['transientSince'], 'error' => (string) ($status['error'] ?? '')];
            }
        }

        return $degraded;
    }

    public function passed(string $id): void
    {
        if (isset($this->held[$id])) {
            $this->showHeld($id);

            return;
        }
        if (($this->statuses[$id]['state'] ?? null) !== SubscriptionState::Running->value) {
            $this->set(self::entry($id, SubscriptionState::Running->value, null, null, 0, Failure::now(), null));
        }
    }

    /**
     * The first halt stays: the subscription is stuck on that event until a repair.
     *
     * @param array{id: string, type: string} $event
     */
    public function halt(string $id, array $event, string $error, int $attempts): void
    {
        if ($this->isHalted($id)) {
            return;
        }
        $this->set(self::entry($id, SubscriptionState::Halted->value, $event, $error, $attempts, Failure::now(), null));
        ($this->log)('critical', sprintf('Subscription %s halted at event %s (%s) after %d attempts; repair it with `ops retry %s` or `ops skip %s %s`: %s', $id, $event['id'], $event['type'], $attempts, $id, $id, $event['id'], $error));
    }

    /**
     * Reads the stored state again, for a repair an operator made while the process runs.
     * True when a halt was lifted.
     */
    public function refresh(string $id): bool
    {
        if (!$this->isHalted($id)) {
            return false;
        }
        try {
            $stored = $this->store?->load($id);
        } catch (\Throwable) {
            return false;
        }
        if ($stored === null || ($stored['state'] ?? null) === SubscriptionState::Halted->value) {
            return false;
        }
        $this->statuses[$id] = self::entry($id, SubscriptionState::Running->value, null, null, 0, (string) ($stored['since'] ?? Failure::now()), null);

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function statuses(): array
    {
        $all = $this->statuses;
        ksort($all);

        return array_values($all);
    }

    /** @param array<string, mixed> $status */
    private function set(array $status): void
    {
        $this->statuses[$status['id']] = $status;
        $this->write($status);
    }

    /** @param array<string, mixed> $status */
    private function write(array $status): void
    {
        $this->stored[$status['id']] = false;
        try {
            $this->store?->save($status);
            $this->stored[$status['id']] = true;
        } catch (\Throwable $e) {
            // a store that cannot take the report now gets the next one; the count lives on in memory meanwhile
            ($this->log)('warning', sprintf('Subscription %s: status not saved: %s', $status['id'], $e->getMessage()));
        }
    }

    /**
     * @param array{id: string, type: string}|null $event
     * @return array<string, mixed>
     */
    private static function entry(string $id, string $state, ?array $event, ?string $error, int $attempts, string $since, ?string $transientSince): array
    {
        return ['id' => $id, 'state' => $state, 'event' => $event, 'error' => $error, 'attempts' => $attempts, 'since' => $since, 'transientSince' => $transientSince];
    }
}
