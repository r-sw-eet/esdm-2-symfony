<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Subscription\SubscriptionState;
use App\Shared\Process\MongoProcessStore;
use App\Shared\Process\ProcessRunner;
use App\Shared\Subscription\MongoSubscriptions;
use MongoDB\Database;

/**
 * What the read store says about every subscription and process instance (1001 M16): the source of
 * /health and of `ops status`, and where `ops` repairs a halt.
 */
final class StatusBoard
{
    /**
     * @param list<string> $subscriptions every subscription id the worker runs, listed before it registered them
     * @param list<string> $managers the process managers, by name
     */
    public function __construct(
        private readonly Database $database,
        private readonly array $subscriptions,
        private readonly array $managers,
    ) {
    }

    /** The same board over another handle on the read store, such as one with a deadline. */
    public function on(Database $database): self
    {
        return new self($database, $this->subscriptions, $this->managers);
    }

    public function cursors(): MongoSubscriptions
    {
        return new MongoSubscriptions($this->database);
    }

    /** @return list<array<string, mixed>> every subscription's stored status, sorted by id */
    public function statuses(): array
    {
        $listed = [];
        foreach ($this->cursors()->all() as $status) {
            if (in_array($status['id'], $this->subscriptions, true)) {
                $listed[$status['id']] = $status;
            }
        }
        foreach ($this->subscriptions as $id) {
            // the worker has not reached it yet: running, as a new subscription starts
            $listed[$id] ??= ['id' => $id, 'state' => SubscriptionState::Running->value, 'event' => null, 'error' => null, 'attempts' => 0, 'since' => null, 'transientSince' => null];
        }
        ksort($listed);

        return array_values($listed);
    }

    /**
     * @param int|null $cap per manager, the first by instance id; null lists every one (`ops status`)
     * @return list<array<string, mixed>>
     */
    public function haltedProcesses(?int $cap = MongoProcessStore::HALTED_LIST_CAP): array
    {
        $out = [];
        $store = new MongoProcessStore($this->database);
        foreach ($this->managers as $manager) {
            foreach ($store->haltedInstances($manager, $cap) as $instance) {
                $out[] = ProcessRunner::haltedEntry($manager, $instance);
            }
        }

        return $out;
    }

    /**
     * The report with every list read on a handle that holds the time left of one deadline; a read the
     * deadline leaves no time for is not sent, and its list reads as ERROR.
     *
     * @param array<string, string> $stores
     * @param \Closure(): ?Database $handle a handle with the time left, null once it is up
     * @return array<string, mixed>
     */
    public function reportWithin(array $stores, \Closure $handle): array
    {
        $read = static function (\Closure $list) use ($handle): ?array {
            $database = $handle();
            if ($database === null) {
                return null;
            }
            try {
                return $list($database);
            } catch (\Throwable) {
                return null;
            }
        };
        $subscriptions = $read(fn (Database $database): array => $this->on($database)->statuses());
        $processes = [];
        foreach ($this->managers as $manager) {
            $halted = $read(static function (Database $database) use ($manager): array {
                return array_map(static fn (array $instance): array => ProcessRunner::haltedEntry($manager, $instance), (new MongoProcessStore($database))->haltedInstances($manager));
            });
            if ($halted === null) {
                $processes = null;
                break;
            }
            $processes = [...$processes, ...$halted];
        }

        return Health::report($stores, $subscriptions, $processes);
    }

    /**
     * @param array<string, string> $stores
     * @return array<string, mixed>
     */
    public function report(array $stores): array
    {
        try {
            $subscriptions = $this->statuses();
        } catch (\Throwable) {
            $subscriptions = null;
        }
        try {
            $processes = $this->haltedProcesses();
        } catch (\Throwable) {
            $processes = null;
        }

        return Health::report($stores, $subscriptions, $processes);
    }

    /** The manager a `pm_<manager>_1` id names, or null. */
    public function manager(string $id): ?string
    {
        foreach ($this->managers as $manager) {
            if (ProcessRunner::subscriptionIdOf($manager) === $id) {
                return $manager;
            }
        }

        return null;
    }
}
