<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/**
 * Reads a stored event the way a subscription takes it: the envelope, then every field the model
 * gives its type in that JSON type (family rule D7). An event that does not fit is undecodable, which
 * the failure rule counts; nothing is stored or acted on for it.
 */
final class EventSchema
{
    /**
     * @param array<string, mixed> $raw a CloudEvent as the store hands it over
     * @param array<string, array<string, string|array{0: string, 1: mixed}>> $fields store type => field => type (EventTypes::FIELDS)
     * @throws UndecodableEvent
     */
    public static function decode(array $raw, array $fields): StoredEvent
    {
        $event = StoredEvent::fromArray($raw);
        $misfit = self::misfitIn($event->payload, $fields[$event->type] ?? []);
        if ($misfit !== null) {
            throw new UndecodableEvent(sprintf('event %s (%s): %s', $event->id, $event->type, $misfit));
        }

        return $event;
    }

    /**
     * The write side's half of the same rule: an event its own readers would refuse is never stored.
     *
     * @param array<string, array<string, string|array{0: string, 1: mixed}>> $fields
     * @throws SchemaMismatch
     */
    public static function assertWritable(DomainEvent $event, array $fields): void
    {
        $misfit = self::misfitIn($event->data, $fields[$event->type] ?? []);
        if ($misfit !== null) {
            throw new SchemaMismatch($event->type, sprintf('event %s: %s', $event->type, $misfit));
        }
    }

    /**
     * The first value that does not fit its type, items and properties included, as "path is X, the model says Y".
     *
     * @param array<string, mixed> $payload
     * @param array<string, string|array{0: string, 1: mixed}> $types
     */
    public static function misfitIn(array $payload, array $types): ?string
    {
        foreach ($types as $field => $type) {
            $misfit = self::misfit($payload[$field] ?? null, $type, (string) $field);
            if ($misfit !== null) {
                return $misfit;
            }
        }

        return null;
    }

    /** @param string|array{0: string, 1: mixed} $type */
    public static function misfit(mixed $value, string|array $type, string $path): ?string
    {
        $at = self::locate($value, $type, $path);

        return $at === null ? null : sprintf('%s is %s, the model says %s', $at[0], $at[2], $at[1]);
    }

    /**
     * Where a value breaks its type: a type is a JSON type, or [array, item type] or [object, property => type].
     * Objects are loose: a key the model does not declare is kept and not checked.
     *
     * @param string|array{0: string, 1: mixed} $type
     * @return array{0: string, 1: string, 2: string}|null the path, the type it must have, the type it has
     */
    public static function locate(mixed $value, string|array $type, string $path): ?array
    {
        if ($value === null) {
            return null;
        }
        [$kind, $inner] = is_array($type) ? $type : [$type, null];
        if (!self::fits($value, $kind)) {
            return [$path, $kind, get_debug_type($value)];
        }
        if ($kind === 'array' && $inner !== null) {
            foreach (array_values($value) as $index => $item) {
                $at = self::locate($item, $inner, $path . '[' . $index . ']');
                if ($at !== null) {
                    return $at;
                }
            }
        }
        if ($kind === 'object' && is_array($inner)) {
            foreach ($inner as $property => $propertyType) {
                $at = self::locate($value[$property] ?? null, $propertyType, $path . '.' . $property);
                if ($at !== null) {
                    return $at;
                }
            }
        }

        return null;
    }

    private static function fits(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 2 ** 53),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array', 'object' => is_array($value),
            default => true,
        };
    }
}
