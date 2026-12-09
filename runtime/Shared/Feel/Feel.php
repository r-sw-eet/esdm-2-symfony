<?php

declare(strict_types=1);

namespace App\Shared\Feel;

/**
 * FEEL values at run time (proposal 0002): null goes through, two types do not compare, a predicate holds when it is true.
 * Numbers are 64-bit floating point, and a whole result is an integer again.
 */
final class Feel
{
    private const MAX_WHOLE = 2 ** 53;

    private const MOMENT = '/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d+))?)?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?)?$/D';

    /** The result of a guard, an invariant or a condition: null is not true. */
    public static function holds(mixed $value): bool
    {
        return $value === true;
    }

    public static function and(mixed $a, mixed $b): ?bool
    {
        return $a === false || $b === false ? false : ($a === true && $b === true ? true : null);
    }

    public static function or(mixed $a, mixed $b): ?bool
    {
        return $a === true || $b === true ? true : ($a === false && $b === false ? false : null);
    }

    public static function not(mixed $value): ?bool
    {
        return is_bool($value) ? !$value : null;
    }

    /** Null equals null and nothing else; between two types the answer is null. */
    public static function eq(mixed $a, mixed $b): ?bool
    {
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }
        if (self::isNumber($a) && self::isNumber($b)) {
            return (float) $a === (float) $b;
        }
        [$a, $b] = [$a instanceof \stdClass ? (array) $a : $a, $b instanceof \stdClass ? (array) $b : $b];
        if (is_array($a) && is_array($b)) {
            return self::kind($a) === self::kind($b) || $a === [] || $b === [] ? self::same($a, $b) : null;
        }

        return self::kind($a) === self::kind($b) ? $a === $b : null;
    }

    public static function ne(mixed $a, mixed $b): ?bool
    {
        return self::not(self::eq($a, $b));
    }

    public static function lt(mixed $a, mixed $b): ?bool
    {
        $order = self::order($a, $b);

        return $order === null ? null : $order < 0;
    }

    public static function le(mixed $a, mixed $b): ?bool
    {
        $order = self::order($a, $b);

        return $order === null ? null : $order <= 0;
    }

    public static function gt(mixed $a, mixed $b): ?bool
    {
        $order = self::order($a, $b);

        return $order === null ? null : $order > 0;
    }

    public static function ge(mixed $a, mixed $b): ?bool
    {
        $order = self::order($a, $b);

        return $order === null ? null : $order >= 0;
    }

    /** A text that is no date equals the same text only, and has no order. */
    public static function eqTime(mixed $a, mixed $b): ?bool
    {
        $order = self::instants($a, $b);

        return $order === null ? self::eq($a, $b) : $order === 0;
    }

    public static function neTime(mixed $a, mixed $b): ?bool
    {
        return self::not(self::eqTime($a, $b));
    }

    public static function ltTime(mixed $a, mixed $b): ?bool
    {
        $order = self::instants($a, $b);

        return $order === null ? null : $order < 0;
    }

    public static function leTime(mixed $a, mixed $b): ?bool
    {
        $order = self::instants($a, $b);

        return $order === null ? null : $order <= 0;
    }

    public static function gtTime(mixed $a, mixed $b): ?bool
    {
        $order = self::instants($a, $b);

        return $order === null ? null : $order > 0;
    }

    public static function geTime(mixed $a, mixed $b): ?bool
    {
        $order = self::instants($a, $b);

        return $order === null ? null : $order >= 0;
    }

    /**
     * `x in [p, q]`: true or false, never null; a null matches a null item only.
     *
     * @param array<mixed> $items
     * @param (\Closure(mixed, mixed): ?bool)|null $same
     */
    public static function within(mixed $value, array $items, ?\Closure $same = null): bool
    {
        $same ??= self::eq(...);
        foreach ($items as $item) {
            if ($same($value, $item) === true) {
                return true;
            }
        }

        return false;
    }

    public static function add(mixed $a, mixed $b): int|float|null
    {
        return self::numbers($a, $b) ? self::number((float) $a + (float) $b) : null;
    }

    public static function sub(mixed $a, mixed $b): int|float|null
    {
        return self::numbers($a, $b) ? self::number((float) $a - (float) $b) : null;
    }

    public static function mul(mixed $a, mixed $b): int|float|null
    {
        return self::numbers($a, $b) ? self::number((float) $a * (float) $b) : null;
    }

    /** A zero divisor gives null. */
    public static function div(mixed $a, mixed $b): int|float|null
    {
        return self::numbers($a, $b) && (float) $b !== 0.0 ? self::number((float) $a / (float) $b) : null;
    }

    public static function neg(mixed $value): int|float|null
    {
        return self::isNumber($value) ? self::number(-(float) $value) : null;
    }

    public static function path(mixed $target, string $property): mixed
    {
        $target = $target instanceof \stdClass ? (array) $target : $target;

        return is_array($target) ? $target[$property] ?? null : null;
    }

    /**
     * True when every item holds, false when one does not, else null.
     *
     * @param \Closure(mixed): mixed $test
     */
    public static function every(mixed $items, \Closure $test): ?bool
    {
        return self::isList($items) ? array_reduce($items, static fn (?bool $all, mixed $item): ?bool => self::and($all, $test($item)), true) : null;
    }

    /** @param \Closure(mixed): mixed $test */
    public static function some(mixed $items, \Closure $test): ?bool
    {
        return self::isList($items) ? array_reduce($items, static fn (?bool $any, mixed $item): ?bool => self::or($any, $test($item)), false) : null;
    }

    /**
     * @param \Closure(mixed): mixed $test
     * @return list<mixed>|null
     */
    public static function filter(mixed $items, \Closure $test): ?array
    {
        return self::isList($items) ? array_values(array_filter($items, static fn (mixed $item): bool => self::holds($test($item)))) : null;
    }

    public static function count(mixed $items): ?int
    {
        return self::isList($items) ? count($items) : null;
    }

    /** In list order as binary64; the sum of nothing is 0. */
    public static function sum(mixed $items): int|float|null
    {
        return self::isList($items) ? array_reduce($items, static fn (int|float|null $total, mixed $item): int|float|null => self::add($total, $item), 0) : null;
    }

    /** @param (\Closure(mixed, mixed): ?bool)|null $same */
    public static function listContains(mixed $items, mixed $value, ?\Closure $same = null): ?bool
    {
        return self::isList($items) ? self::within($value, $items, $same) : null;
    }

    public static function startsWith(mixed $text, mixed $part): ?bool
    {
        return is_string($text) && is_string($part) ? str_starts_with($text, $part) : null;
    }

    public static function endsWith(mixed $text, mixed $part): ?bool
    {
        return is_string($text) && is_string($part) ? str_ends_with($text, $part) : null;
    }

    public static function contains(mixed $text, mixed $part): ?bool
    {
        return is_string($text) && is_string($part) ? str_contains($text, $part) : null;
    }

    /** The day of a date or date-time text, in UTC; null for a day that does not exist. */
    public static function date(mixed $value): ?string
    {
        return self::moment($value)[0]?->format('Y-m-d');
    }

    /** A date stays a date; a date-time keeps its time of day, in UTC with milliseconds. */
    public static function shift(mixed $value, int $days): ?string
    {
        [$at, $timed] = self::moment($value);

        // UTC has no clock change, so a day is always 24 hours
        $at = $at?->modify(sprintf('%+d days', $days));

        return $at !== null && self::inRange($at) ? $at->format($timed ? 'Y-m-d\TH:i:s.v\Z' : 'Y-m-d') : null;
    }

    public static function today(): string
    {
        return substr(self::now(), 0, 10);
    }

    public static function now(): string
    {
        [$fraction, $second] = explode(' ', microtime());

        return gmdate('Y-m-d\TH:i:s', (int) $second) . substr($fraction, 1, 4) . 'Z';
    }

    /**
     * A mapped optional field: a null states nothing, so the field is left out.
     *
     * @return array<string, mixed>
     */
    public static function given(string $name, mixed $value): array
    {
        return $value === null ? [] : [$name => $value];
    }

    /** @return array{0: ?\DateTimeImmutable, 1: bool} the instant of a date or date-time text, and whether it has a time of day */
    private static function moment(mixed $value): array
    {
        if (!is_string($value) || preg_match(self::MOMENT, $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return [null, false];
        }
        $timed = isset($m[4]);
        [$hour, $minute, $second] = [(int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)];
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return [null, false];
        }
        $millis = substr(str_pad($m[7] ?? '', 3, '0'), 0, 3);
        $zone = ($m[8] ?? '') === '' || $m[8] === 'Z' ? '+00:00' : $m[8];
        $at = new \DateTimeImmutable(sprintf('%s-%s-%sT%02d:%02d:%02d.%s%s', $m[1], $m[2], $m[3], $hour, $minute, $second, $millis, $zone));

        $at = $at->setTimezone(new \DateTimeZone('UTC'));

        return self::inRange($at) ? [$at, $timed] : [null, false];
    }

    /** The years 0001 to 9999: what every language of the family can hold. */
    private static function inRange(\DateTimeImmutable $at): bool
    {
        $year = (int) $at->format('Y');

        return $year >= 1 && $year <= 9999;
    }

    /** Two texts of which one is declared as a date or a date-time: the order of their instants, a date being its midnight in UTC. */
    private static function instants(mixed $a, mixed $b): ?int
    {
        [$x, $y] = [self::moment($a)[0], self::moment($b)[0]];

        return $x === null || $y === null ? null : $x <=> $y;
    }

    private static function order(mixed $a, mixed $b): ?int
    {
        return match (true) {
            self::numbers($a, $b) => (float) $a <=> (float) $b,
            is_string($a) && is_string($b) => strcmp($a, $b),
            default => null,
        };
    }

    private static function number(float $value): int|float|null
    {
        if (!is_finite($value)) {
            return null;
        }

        return floor($value) === $value && abs($value) < self::MAX_WHOLE ? (int) $value : $value;
    }

    private static function numbers(mixed $a, mixed $b): bool
    {
        return self::isNumber($a) && self::isNumber($b);
    }

    /** @phpstan-assert-if-true int|float $value */
    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    /** @phpstan-assert-if-true list<mixed> $value */
    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    private static function kind(mixed $value): string
    {
        return match (true) {
            self::isNumber($value) => 'number',
            self::isList($value) => 'list',
            is_array($value), $value instanceof \stdClass => 'object',
            default => get_debug_type($value),
        };
    }

    /**
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private static function same(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (!array_key_exists($key, $b) || self::eq($value, $b[$key]) !== true) {
                return false;
            }
        }

        return true;
    }
}
