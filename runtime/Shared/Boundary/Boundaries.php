<?php

declare(strict_types=1);

namespace App\Shared\Boundary;

use App\Shared\EventStore\BoundaryCondition;
use App\Shared\EventStore\DomainEvent;
use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\StoredEvent;
use App\Shared\Feel\Feel;
use App\Shared\InvariantViolation;

/**
 * The shared planner of 0007 consistency boundaries (1001 M15): which instances new events touch,
 * whether the history of an instance with them breaks an invariant, and the refusal when it does.
 *
 * @phpstan-import-type Clause from BoundaryCondition
 * @phpstan-type Instance array{boundary: class-string, keys: array<string, mixed>, clauses: list<Clause>}
 */
final class Boundaries
{
    /**
     * Judges every instance the events touch as of one position of the store; the append holds only if nothing of them
     * came after it. Null when the events touch none.
     *
     * @param list<class-string> $boundaries
     * @param list<DomainEvent> $events
     * @param array{class-string, array<string, mixed>}|null $bound
     * @param array<string, list<string>> $allowed per boundary the invariants that do not stop the command while they are broken already
     */
    public static function guard(EventStore $store, string $command, array $boundaries, array $events, ?array $bound = null, array $allowed = []): ?BoundaryCondition
    {
        $instances = self::plan($boundaries, $events, $bound);
        if ($instances === []) {
            return null;
        }
        $clauses = [];
        foreach (array_merge(...array_column($instances, 'clauses')) as $clause) {
            $clauses[json_encode($clause, JSON_THROW_ON_ERROR)] = $clause;
        }
        $clauses = array_values($clauses);
        $position = $store->head();
        $stored = $store->query($clauses);
        foreach ($instances as $instance) {
            $broken = self::check($instance, $stored, $events, $allowed[$instance['boundary']::NAME] ?? []);
            if ($broken !== null) {
                throw self::refuse($command, $instance['boundary'], $broken);
            }
        }

        return new BoundaryCondition($clauses, $position, $instances[count($instances) - 1]['boundary']::NAME);
    }

    /**
     * @param list<class-string> $boundaries
     * @param list<DomainEvent> $events
     * @param array{class-string, array<string, mixed>}|null $bound the instance the command is bound to, touched whatever its events are (0007 section 8)
     * @return list<Instance> each once
     */
    public static function plan(array $boundaries, array $events, ?array $bound = null): array
    {
        $touched = [];
        $add = static function (string $boundary, array $keys) use (&$touched): void {
            $values = array_map(static fn (string $name): mixed => $keys[$name], $boundary::KEYS);
            $touched[$boundary . json_encode($values, JSON_THROW_ON_ERROR)] = ['boundary' => $boundary, 'keys' => $keys, 'clauses' => self::clauses($boundary, $keys)];
        };
        if ($bound !== null) {
            $add(...$bound);
        }
        foreach ($boundaries as $boundary) {
            foreach ($events as $event) {
                foreach ($boundary::CRITERIA[$event->type] ?? [] as $comparisons) {
                    $keys = self::instance($boundary, $comparisons, $event->data);
                    if ($keys !== null) {
                        $add($boundary, $keys);
                    }
                }
            }
        }

        return array_values($touched);
    }

    /**
     * The invariant the instance would break with the new events, or null; an allowed one only if it held before them.
     *
     * @param Instance $instance
     * @param iterable<StoredEvent> $stored
     * @param list<DomainEvent> $events
     * @param list<string> $allowed
     */
    public static function check(array $instance, iterable $stored, array $events, array $allowed = []): ?string
    {
        ['boundary' => $boundary, 'keys' => $keys] = $instance;
        $before = $new = [];
        foreach ($stored as $event) {
            if (self::belongs($instance, $event->type, $event->payload)) {
                $before[] = ['type' => $boundary::TYPES[$event->type], 'data' => $event->payload];
            }
        }
        foreach ($events as $event) {
            if (self::belongs($instance, $event->type, $event->data)) {
                $new[] = ['type' => $boundary::TYPES[$event->type], 'data' => $event->data];
            }
        }
        $excused = $allowed === [] ? [] : array_intersect($allowed, iterator_to_array($boundary::broken($before, $keys), false));
        foreach ($boundary::broken([...$before, ...$new], $keys) as $name) {
            if (!in_array($name, $excused, true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The refusal of a write: the invariant it breaks, or without one the races it lost (CONCURRENT_WRITE).
     *
     * @param class-string $boundary
     */
    public static function refuse(string $command, string $boundary, ?string $invariant, int $attempts = 0): InvariantViolation
    {
        return new InvariantViolation($command, $boundary::NAME, $invariant, $attempts);
    }

    /**
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     * @return list<Clause>
     */
    private static function clauses(string $boundary, array $keys): array
    {
        $clauses = [];
        foreach ($boundary::CRITERIA as $type => $alternatives) {
            foreach ($alternatives as $comparisons) {
                $data = [];
                foreach ($comparisons as [$field, $key, $literal]) {
                    $data[$field] = $key === null ? $literal : $keys[$key];
                }
                $clauses[] = ['type' => $type, 'data' => $data];
            }
        }

        return $clauses;
    }

    /**
     * The keys an event gives by one group of comparisons; null when it lacks one or a fixed value is another.
     *
     * @param class-string $boundary
     * @param list<array{string, ?string, mixed}> $comparisons
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private static function instance(string $boundary, array $comparisons, array $data): ?array
    {
        $keys = $boundary::FIXED;
        foreach ($comparisons as [$field, $key, $literal]) {
            $value = $data[$field] ?? null;
            $wanted = $key === null ? $literal : $boundary::FIXED[$key] ?? null;
            if ($wanted !== null && !Feel::holds(Feel::eq($value, $wanted))) {
                return null;
            }
            if ($key !== null) {
                $keys[$key] = $value;
            }
        }
        foreach ($boundary::KEYS as $name) {
            if (!isset($keys[$name])) {
                return null;
            }
        }

        return $keys;
    }

    /**
     * @param Instance $instance
     * @param array<string, mixed> $data
     */
    private static function belongs(array $instance, string $type, array $data): bool
    {
        foreach ($instance['clauses'] as $clause) {
            if ($clause['type'] !== $type) {
                continue;
            }
            foreach ($clause['data'] as $field => $value) {
                if (!Feel::holds(Feel::eq($data[$field] ?? null, $value))) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }
}
