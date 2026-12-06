<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Shared\EventStore\EventSchema;

/**
 * The body of a command request: a JSON object whose fields fit the command's JSON types.
 * Anything else is refused with 400 before the command is built.
 */
final class Payload
{
    /** @return array<string, mixed>|null the body's fields, or null when the body is not one JSON object */
    public static function fields(string $body): ?array
    {
        try {
            $object = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$object instanceof \stdClass) {
            return null;
        }

        return (array) json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string|array{0: string, 1: mixed}> $types field name => JSON Schema type
     * @return string|null the first field whose value has the wrong type; null and absent fields fall back to defaults
     */
    public static function misfit(array $data, array $types): ?string
    {
        return self::check($data, $types)[0] ?? null;
    }

    /**
     * The first value of the wrong type and the type it must have. An item or property is passed into the
     * event as it is, so it must fit exactly what the event's readers take (EventSchema).
     *
     * @param array<string, string|array{0: string, 1: mixed}> $types
     * @return array{0: string, 1: string}|null
     */
    public static function check(array $data, array $types): ?array
    {
        foreach ($types as $field => $type) {
            $value = $data[$field] ?? null;
            [$kind, $inner] = is_array($type) ? $type : [$type, null];
            if ($value !== null && !self::fits($value, $kind)) {
                return [(string) $field, $kind];
            }
            if ($value !== null && $inner !== null && ($at = EventSchema::locate($value, $type, (string) $field)) !== null) {
                return [$at[0], $at[1]];
            }
        }

        return null;
    }

    /** @return array<string, mixed> the 400 answer in 0004's error shape */
    public static function refusal(string $command, ?string $field = null, ?string $type = null): array
    {
        $details = ['errorCode' => $field === null ? 'INVALID_BODY' : 'INVALID_INPUT', 'command' => $command];
        if ($field !== null) {
            $details['field'] = $field;
        }

        return [
            'error' => 'INVALID_INPUT',
            'message' => $field === null ? 'the body must be a JSON object' : sprintf('%s must be %s', $field, self::article($type ?? 'value')),
            'details' => $details,
        ];
    }

    private static function fits(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 2 ** 53),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value),
            default => true,
        };
    }

    private static function article(string $type): string
    {
        return (in_array($type[0] ?? '', ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ') . $type;
    }
}
