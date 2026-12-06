<?php

declare(strict_types=1);

namespace App\Shared\Process;

/**
 * Where the instances live (1001 M11 instance store port). One instance is one record, so a reaction's
 * new state, timers, position, retirement, pending commands, failure count and inbox are written in
 * one atomic step (0006 §5).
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
     * @param array<string, mixed> $instance
     */
    public function save(string $manager, array $instance): void;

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
