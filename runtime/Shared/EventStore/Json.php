<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** JSON as the app holds it: objects are arrays, except one that an array would turn into a list, such as `{}`. */
final class Json
{
    private const DEPTH = 512;

    /** A whole number is an integer, written with a fraction or not. */
    private const WHOLE = 2 ** 53;

    /** @throws \JsonException */
    public static function decode(string $json, int $depth = self::DEPTH): mixed
    {
        return self::held(json_decode($json, false, max(1, $depth), JSON_THROW_ON_ERROR));
    }

    public static function isObject(mixed $value): bool
    {
        return $value instanceof \stdClass || (is_array($value) && !array_is_list($value));
    }

    private static function held(mixed $value): mixed
    {
        if (is_float($value) && floor($value) === $value && abs($value) < self::WHOLE) {
            return (int) $value;
        }
        if (is_array($value)) {
            return array_map(self::held(...), $value);
        }
        if (!$value instanceof \stdClass) {
            return $value;
        }
        $properties = array_map(self::held(...), (array) $value);

        return array_is_list($properties) ? (object) $properties : $properties;
    }
}
