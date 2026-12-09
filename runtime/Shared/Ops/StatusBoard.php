<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Process\Instances;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\MongoSubscriptions;
use App\Shared\Subscription\Registry;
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
        return Registry::statuses($this->cursors(), $this->subscriptions);
    }

    /**
     * @param int|null $cap per manager, the first by instance id; null lists every one (`ops status`)
     * @return list<array<string, mixed>>
     */
    public function haltedProcesses(?int $cap = Instances::HALTED_LIST_CAP): array
    {
        $out = [];
        foreach ($this->managers as $manager) {
            array_push($out, ...(new Instances($this->database, $manager))->haltedInstances($cap));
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
        $worker = $read(WorkerBeat::silent(...));
        $subscriptions = $read(fn (Database $database): array => $this->on($database)->statuses());
        $processes = [];
        foreach ($this->managers as $manager) {
            $halted = $read(static fn (Database $database): array => (new Instances($database, $manager))->haltedInstances());
            if ($halted === null) {
                $processes = null;
                break;
            }
            $processes = [...$processes, ...$halted];
        }

        return Health::report($stores, $subscriptions, $processes, $worker);
    }

    public function has(string $subscription): bool
    {
        return in_array($subscription, $this->subscriptions, true);
    }

    /** The manager a `pm_<manager>_1` id names, or null. */
    public function manager(string $id): ?string
    {
        foreach ($this->managers as $manager) {
            if (Failure::subscriptionId('pm', $manager) === $id) {
                return $manager;
            }
        }

        return null;
    }
}
