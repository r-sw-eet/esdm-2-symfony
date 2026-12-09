<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Symfony;

use Esdm\Generator\Model\Field;

/** Maps JSON-Schema types to PHP type hints and PHP literals. */
final class Types
{
    public static function scalarPhpType(Field $field): string
    {
        return match ($field->jsonType) {
            'string' => 'string',
            'boolean' => 'bool',
            'integer' => 'int',
            'number' => 'float',
            default => 'mixed',
        };
    }

    /**
     * The nullable form of a state property's type. `mixed` already includes
     * null, so it must NOT be prefixed with `?` (PHP 8 fatal: "Type mixed cannot
     * be marked as nullable"). Every other scalar becomes `?<type>`.
     */
    public static function nullablePhpType(Field $field): string
    {
        return match ($type = self::scalarPhpType($field)) {
            'mixed' => 'mixed',
            'float' => 'int|float|null',
            default => '?' . $type,
        };
    }

    /** The default of the schema, else null: no type has a filler value. */
    public static function defaultLiteral(Field $field): string
    {
        return $field->hasDefault ? self::phpLiteral($field->default) : 'null';
    }

    /** What stands in for a value a stream of an older model lacks. */
    public static function emptyLiteral(Field $field): string
    {
        return match ($field->jsonType) {
            'string' => "''",
            'boolean' => 'false',
            'integer', 'number' => '0',
            'array' => '[]',
            'object' => '(object) []',
            default => 'null',
        };
    }

    /** The type of a field in the doc comment of an array that holds it. */
    public static function docType(Field $field): string
    {
        return match ($type = self::scalarPhpType($field)) {
            'float' => 'int|float',
            default => $type,
        };
    }

    public static function isJson(Field $field): bool
    {
        return in_array($field->jsonType, ['array', 'object'], true);
    }

    /** Single-line PHP literal for a decoded JSON value; one with an object is no constant expression. */
    public static function phpLiteral(mixed $value): string
    {
        if (!is_array($value) && !$value instanceof \stdClass) {
            return var_export($value, true);
        }
        $isList = is_array($value) && array_is_list($value);
        $parts = [];
        foreach ((array) $value as $key => $item) {
            $parts[] = ($isList ? '' : var_export((string) $key, true) . ' => ') . self::phpLiteral($item);
        }

        return (is_array($value) ? '' : '(object) ') . '[' . implode(', ', $parts) . ']';
    }

    public static function isBoolean(Field $field): bool
    {
        return $field->jsonType === 'boolean';
    }
}
