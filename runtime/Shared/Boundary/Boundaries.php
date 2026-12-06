<?php

declare(strict_types=1);

namespace App\Shared\Boundary;

use App\Shared\EventStore\DomainEvent;
use App\Shared\EventStore\StoredEvent;
use App\Shared\InvariantViolation;

/**
 * The shared planner of 0007 consistency boundaries (1001 M15): which instances new events touch,
 * whether the instance's history with them breaks an invariant, and the refusal when it does.
 */
final class Boundaries
{
    /**
     * @param class-string $boundary
     * @param list<DomainEvent> $events
     * @return list<array<string, mixed>> the keys of every instance the events touch, each once
     */
    public static function plan(string $boundary, array $events): array
    {
        $touched = [];
        foreach ($events as $event) {
            $name = $boundary::TYPES[$event->type] ?? null;
            foreach ($name === null ? [] : $boundary::instances($name, $event->data) as $keys) {
                if (!in_array(null, $keys, true)) {
                    $touched[(string) json_encode($keys)] = $keys;
                }
            }
        }

        return array_values($touched);
    }

    /**
     * The invariant the instance would break with the new events, or null.
     *
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     * @param iterable<StoredEvent> $history the instance's events in the store
     * @param list<DomainEvent> $events
     */
    public static function check(string $boundary, array $keys, iterable $history, array $events): ?string
    {
        $items = [];
        foreach ($history as $stored) {
            $items[] = ['type' => $boundary::TYPES[$stored->type] ?? $stored->type, 'data' => $stored->payload];
        }
        foreach ($events as $new) {
            $name = $boundary::TYPES[$new->type] ?? null;
            if ($name !== null && $boundary::belongs($name, $new->data, $keys)) {
                $items[] = ['type' => $name, 'data' => $new->data];
            }
        }

        return $boundary::violated($items, $keys);
    }

    /**
     * The refusal of a write: the invariant it breaks, or without one the races it lost (CONCURRENT_WRITE).
     *
     * @param class-string $boundary
     */
    public static function refuse(string $command, string $boundary, ?string $invariant): InvariantViolation
    {
        return new InvariantViolation($command, $boundary::NAME, $invariant);
    }
}
