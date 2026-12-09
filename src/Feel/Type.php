<?php

declare(strict_types=1);

namespace Esdm\Generator\Feel;

use Esdm\Generator\Model\Field;

/**
 * What a FEEL expression gives, as far as the schemas of the model tell. A type is an array with `is`: any, null,
 * boolean, number (`whole`, `values`, `literal`), string (`time`: date or date-time, `values`, `literal`), list (`item`), object (`of`)
 * or duration. A scope maps the names an expression may use to their types; `*` stands for every other name.
 */
final class Type
{
    public const ANY = ['is' => 'any'];
    public const NULL = ['is' => 'null'];
    public const BOOLEAN = ['is' => 'boolean'];

    /**
     * The type a JSON Schema declares; what it leaves open is `any`.
     *
     * @return array<string, mixed>
     */
    public static function ofSchema(mixed $schema): array
    {
        $schema = is_array($schema) ? $schema : [];
        $format = $schema['format'] ?? null;
        $words = array_values(array_filter((array) ($schema['type'] ?? []), static fn (mixed $t): bool => $t !== 'null'));
        $values = match (true) {
            is_array($schema['enum'] ?? null) => ['values' => array_values($schema['enum'])],
            array_key_exists('const', $schema) => ['values' => [$schema['const']]],
            default => [],
        };

        return match (count($words) === 1 ? $words[0] : null) {
            'string' => ['is' => 'string', 'time' => in_array($format, ['date', 'date-time'], true) ? $format : null] + $values,
            'integer' => ['is' => 'number', 'whole' => true] + $values,
            'number' => ['is' => 'number'] + $values,
            'boolean' => self::BOOLEAN,
            'array' => ['is' => 'list', 'item' => self::ofSchema($schema['items'] ?? null)],
            'object' => ['is' => 'object', 'of' => isset($schema['properties']) ? array_map(self::ofSchema(...), (array) $schema['properties']) : null],
            default => self::ANY,
        };
    }

    /**
     * @param iterable<Field> $fields
     * @return array<string, array<string, mixed>>
     */
    public static function scopeOf(iterable $fields): array
    {
        $scope = [];
        foreach ($fields as $field) {
            $scope[$field->name] = self::ofSchema($field->schema);
        }

        return $scope;
    }

    /**
     * @param iterable<Field> $fields
     * @return array<string, mixed>
     */
    public static function objectOf(iterable $fields): array
    {
        return ['is' => 'object', 'of' => self::scopeOf($fields)];
    }

    /**
     * The common type of one name in several scopes; a name that one of them lacks is left out.
     *
     * @param list<array<string, array<string, mixed>>> $scopes
     * @return array<string, array<string, mixed>>
     */
    public static function common(array $scopes): array
    {
        return $scopes === [] ? [] : array_intersect_key(self::union($scopes), ...$scopes);
    }

    /**
     * Every name of several scopes, with the common type where two of them have it.
     *
     * @param list<array<string, array<string, mixed>>> $scopes
     * @return array<string, array<string, mixed>>
     */
    public static function union(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $scope) {
            foreach ($scope as $name => $type) {
                $out[$name] = isset($out[$name]) ? self::merged($out[$name], $type) : $type;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    public static function merged(array $a, array $b): array
    {
        if ($a['is'] === 'null') {
            return $b;
        }
        if ($b['is'] === 'null') {
            return $a;
        }
        if ($a['is'] !== $b['is']) {
            return self::ANY;
        }
        $values = isset($a['values'], $b['values']) ? ['values' => [...$a['values'], ...$b['values']]] : [];

        return match ($a['is']) {
            'number' => ['is' => 'number', 'whole' => self::whole($a, $b)] + $values,
            'string' => ['is' => 'string', 'time' => self::time($a['time'] ?? null, $b['time'] ?? null)] + $values,
            'list' => ['is' => 'list', 'item' => self::merged($a['item'], $b['item'])],
            'object' => ['is' => 'object', 'of' => $a['of'] === null || $b['of'] === null ? null : self::common([$a['of'], $b['of']])],
            default => ['is' => $a['is']],
        };
    }

    private static function time(?string $a, ?string $b): ?string
    {
        return $a === $b ? $a : ($a === null || $b === null ? null : 'date-time');
    }

    /**
     * Why a value of one type can never be one of the other, at any depth; null when it can.
     *
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     */
    public static function mismatch(array $from, array $to): ?string
    {
        if (self::open($from) || self::open($to)) {
            return null;
        }
        if ($from['is'] !== $to['is']) {
            return sprintf('is %s, not %s', self::article($from), self::article($to));
        }
        if ($from['is'] === 'list') {
            $item = self::mismatch($from['item'], $to['item']);

            return $item === null ? null : 'has items of which each ' . $item;
        }
        foreach ($from['is'] === 'object' ? $to['of'] ?? [] : [] as $name => $type) {
            $inner = isset($from['of'][$name]) ? self::mismatch($from['of'][$name], $type) : null;
            if ($inner !== null) {
                return sprintf('has a "%s" that %s', $name, $inner);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $type */
    public static function article(array $type): string
    {
        return ($type['is'] === 'object' ? 'an ' : 'a ') . $type['is'];
    }

    /**
     * Whether a number made of two others is whole: false is a fraction, null is not known.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function whole(array $a, array $b): ?bool
    {
        [$x, $y] = [$a['whole'] ?? null, $b['whole'] ?? null];

        return $x === false || $y === false ? false : ($x === true && $y === true ? true : null);
    }

    /** @param array<string, mixed> $type */
    public static function open(array $type): bool
    {
        return $type['is'] === 'any' || $type['is'] === 'null';
    }
}
