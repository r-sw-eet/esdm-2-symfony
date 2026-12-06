<?php

declare(strict_types=1);

namespace App\Shared\Process;

/**
 * Where the instances live (1001 M11 instance store port). One instance is one record; each lane
 * writes only its own fields of it in one atomic update (0006 §5): a step its state, timers,
 * position and new commands, the dispatch lane a sent command, the failure handler a count.
 */
interface ProcessStore
{
    /** /health lists at most this many halted instances per process manager, the first by instance id. */
    public const HALTED_LIST_CAP = 100;

    public function setup(string $manager): void;

    /**
     * Runs the work as one unit where the store has transactions; a store without them just runs it.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function atomic(\Closure $work): mixed;

    /** @return array<string, mixed>|null */
    public function load(string $manager, string $key): ?array;

    /**
     * Commits an event's step as one guarded update: only when the stored position is below
     * `$eventPosition` (or missing) and the instance is live, creating the record if there is none.
     * It sets state, position, retired, retiredAt, timers and nextDue and appends `$commands` to the
     * outbox; it never writes the outbox as a whole, the counts, the inbox or the halt. False when
     * another writer got there first (the caller reads again and reapplies).
     *
     * @param array<string, mixed> $instance
     * @param list<array<string, mixed>> $commands this step's new outbox commands
     */
    public function stepped(string $manager, array $instance, array $commands, int $eventPosition): bool;

    /**
     * Commits a timer's step like stepped(), guarded by the stored position still being
     * `$fromPosition` (the one the step was computed from), the instance live and `$timer` still armed
     * as `$armingId`, never creating a record. False when another writer advanced the instance or
     * fired the same arming: the caller fires nothing more from that view.
     *
     * @param array<string, mixed> $instance
     * @param list<array<string, mixed>> $commands this step's new outbox commands
     */
    public function fired(string $manager, array $instance, array $commands, int $fromPosition, string $timer, string $armingId): bool;

    /**
     * Keeps an event for an instance that cannot apply it now (halted, or its inbox not yet drained):
     * the inbox entry first, then the parked mark, nothing else of the record.
     *
     * @param array<string, mixed> $entry position, type, name, data, time
     */
    public function park(string $manager, string $key, array $entry): void;

    /** Takes the event at `$position` out of a repaired instance's inbox, and the parked mark with the last one. */
    public function unpark(string $manager, string $key, int $position): void;

    /** Clears the step failure count, only while it still counts `$step`; called after that step committed. */
    public function forgive(string $manager, string $key, string $step): void;

    /**
     * Atomically writes only a failure count and, when applicable, the halt and waiting event.
     * Returns false when the record changed since the count was read.
     *
     * @param array<string, mixed>|null $haltRecord
     * @param array<string, mixed>|null $inboxEntry
     */
    public function counted(string $manager, string $key, string $step, string $counter, int $count, bool $halt, ?array $haltRecord, ?array $inboxEntry, ?array $fallbackDoc = null): bool;

    /**
     * Notes that the outbox command `$commandId` went out, by removing it alone. A whole-record
     * save here would race the reactions writing the same instance and drop what they armed in
     * between (the r4 kill-window loss).
     */
    public function sent(string $manager, string $key, string $commandId): void;

    /** @return list<array<string, mixed>> at most $limit instances that are not halted and whose earliest timer is due, the longest due first */
    public function due(string $manager, string $now, int $limit): array;

    /** The earliest due time of a timer of an instance that is not halted, null when none waits. */
    public function nextDue(string $manager): ?string;

    /** @return list<array<string, mixed>> at most $limit instances, not halted, with commands still to dispatch: those with a key after $after, in key order */
    public function pending(string $manager, int $limit, string $after): array;

    /** @return list<array<string, mixed>> at most $limit instances an operator repaired whose inbox waits to be applied */
    public function replaying(string $manager, int $limit): array;

    /** @return list<array<string, mixed>> the halted instances by key, at most $cap of them (null: every one) */
    public function haltedInstances(string $manager, ?int $cap = self::HALTED_LIST_CAP): array;
}
