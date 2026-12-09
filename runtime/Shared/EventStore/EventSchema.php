<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/**
 * Values against the JSON Schema of the model. Nothing is converted, and a key the model does not declare is
 * kept unchecked. An event that does not fit is never written, and a stored one is undecodable.
 *
 * @phpstan-type Issue array{path: list<string|int>, message: string}
 */
final class EventSchema
{
    /**
     * @param array<string, mixed> $raw a CloudEvent as the store hands it over
     * @param array<string, array<string, mixed>> $schemas by event type (EventTypes::FIELDS)
     * @throws UndecodableEvent
     */
    public static function decode(array $raw, array $schemas): StoredEvent
    {
        $event = StoredEvent::fromArray($raw);
        $schema = $schemas[$event->type] ?? ['type' => 'object'];
        $issue = self::issues($event->payload === [] ? new \stdClass() : $event->payload, $schema)[0] ?? null;
        if ($issue !== null) {
            throw new UndecodableEvent(sprintf('event %s (%s): %s %s', $event->id, $event->type, self::named($issue['path']), $issue['message']));
        }

        return $event;
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     * @throws SchemaMismatch
     */
    public static function assertWritable(DomainEvent $event, array $schemas): void
    {
        self::checkPayload($event->type, $event->data === [] ? new \stdClass() : $event->data, $schemas[$event->type] ?? ['type' => 'object']);
    }

    /**
     * @param array<string, mixed> $schema
     * @throws SchemaMismatch
     */
    public static function checkPayload(string $type, mixed $payload, array $schema): void
    {
        $issue = self::issues($payload, $schema)[0] ?? null;
        if ($issue !== null) {
            throw new SchemaMismatch($type, sprintf('event %s: %s %s', $type, self::named($issue['path']), $issue['message']), $issue['path']);
        }
    }

    /**
     * Every value that breaks the schema, in the order of the schema.
     *
     * @param array<string, mixed> $schema
     * @param list<string|int> $path
     * @return list<Issue>
     */
    public static function issues(mixed $value, array $schema, array $path = []): array
    {
        $types = (array) ($schema['type'] ?? []);
        if ($types === []) {
            return [];
        }
        if (array_filter($types, static fn (string $type): bool => self::fits($value, $type)) === []) {
            return [['path' => $path, 'message' => 'must be ' . implode(' or ', $types)]];
        }
        $issues = [];
        if (is_array($value) && array_is_list($value) && isset($schema['items'])) {
            foreach ($value as $index => $item) {
                array_push($issues, ...self::issues($item, $schema['items'], [...$path, $index]));
            }
        } elseif (Json::isObject($value)) {
            $properties = (array) $value;
            foreach ($schema['properties'] ?? [] as $name => $property) {
                if (array_key_exists($name, $properties)) {
                    array_push($issues, ...self::issues($properties[$name], $property, [...$path, (string) $name]));
                } elseif (in_array((string) $name, $schema['required'] ?? [], true) && !array_key_exists('default', $property)) {
                    $issues[] = ['path' => [...$path, (string) $name], 'message' => 'is required'];
                }
            }
        }

        return $issues;
    }

    /** @param list<string|int> $path */
    public static function named(array $path): string
    {
        $name = '';
        foreach ($path as $part) {
            $name .= is_int($part) ? '[' . $part . ']' : ($name === '' ? '' : '.') . $part;
        }

        return $name === '' ? 'the payload' : $name;
    }

    private static function fits(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => Json::isObject($value),
            'null' => $value === null,
            default => true,
        };
    }
}
