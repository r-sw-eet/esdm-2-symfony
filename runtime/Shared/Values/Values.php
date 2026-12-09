<?php

declare(strict_types=1);

namespace App\Shared\Values;

/**
 * The value words of JSON Schema, the same in every language of the family. A word about texts says nothing about
 * a number, and so on. Objects are arrays, except one that an array would turn into a list, such as `{}`.
 *
 * @phpstan-type Issue array{path: list<string|int>, message: string}
 */
final class Values
{
    private const WHOLE = 2 ** 53;
    private const DAY = '/^(\d{4})-(\d{2})-(\d{2})$/D';
    private const TIME = '/^(\d{4}-\d{2}-\d{2})T((?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)(?:\.(\d+))?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D';

    /** Whether two JSON values are equal: 1 and 1.0 are one number, the order of the keys does not count. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    /** A day that exists, in the years 0001 to 9999. */
    public static function isDay(string $text): bool
    {
        return preg_match(self::DAY, $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** A date-time in UTC with milliseconds, the rest cut off; null when the text is none. */
    public static function inUtc(string $text): ?string
    {
        if (preg_match(self::TIME, $text, $m) !== 1 || !self::isDay($m[1])) {
            return null;
        }
        $at = new \DateTimeImmutable($m[1] . 'T' . $m[2] . '.' . substr(str_pad($m[3], 3, '0'), 0, 3) . $m[4]);
        $utc = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');

        return strlen($utc) === 24 && self::isDay(substr($utc, 0, 10)) ? $utc : null;
    }

    /**
     * The value with its date-times in UTC; what breaks the rule goes to `issues`.
     *
     * @param array<string, mixed> $rule
     * @param list<string|int> $path
     * @param list<Issue> $issues
     */
    public static function judge(array $rule, mixed $value, array $path, array &$issues): mixed
    {
        $word = self::broken($rule, $value);
        if ($word !== null) {
            $issues[] = ['path' => $path, 'message' => 'breaks ' . $word . ': ' . json_encode($rule[$word], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];

            return $value;
        }
        if (is_string($value)) {
            return ($rule['format'] ?? null) === 'date-time' ? self::inUtc($value) : $value;
        }
        if (is_array($value) && array_is_list($value)) {
            foreach (isset($rule['items']) ? $value : [] as $i => $item) {
                $value[$i] = self::judge($rule['items'], $item, [...$path, $i], $issues);
            }

            return $value;
        }
        if (!is_array($value) && !$value instanceof \stdClass) {
            return $value;
        }
        $out = (array) $value;
        foreach ($rule['required'] ?? [] as $name) {
            if (!array_key_exists($name, $out)) {
                $issues[] = ['path' => [...$path, $name], 'message' => 'is required'];
            }
        }
        foreach ((array) ($rule['properties'] ?? []) as $name => $inner) {
            if (array_key_exists($name, $out)) {
                $out[$name] = self::judge((array) $inner, $out[$name], [...$path, (string) $name], $issues);
            }
        }

        return $value instanceof \stdClass ? (object) $out : $out;
    }

    /** Why an open value would not come back from the stores as it was sent, or null. A list of open values, no recursion. */
    public static function unkept(mixed $value): ?string
    {
        $open = [$value];
        while ($open !== []) {
            $next = array_pop($open);
            if ((is_int($next) || is_float($next)) && abs($next) >= self::WHOLE) {
                return 'a number beyond 2^53 is not kept';
            }
            if (!is_array($next) && !$next instanceof \stdClass) {
                continue;
            }
            $isList = is_array($next) && array_is_list($next);
            foreach ((array) $next as $key => $child) {
                // names that a driver or a language of the family takes for something else than a key
                if (!$isList && (str_starts_with((string) $key, '$') || $key === '__proto__' || $key === '_bsontype')) {
                    return sprintf('the key "%s" is not kept', $key);
                }
                $open[] = $child;
            }
        }

        return null;
    }

    /**
     * The first word of the rule the value breaks.
     *
     * @param array<string, mixed> $rule
     */
    private static function broken(array $rule, mixed $value): ?string
    {
        $isList = is_array($value) && array_is_list($value);
        $keeps = [
            'type' => static fn (mixed $of): bool => array_filter((array) $of, static fn (string $type): bool => self::isType($value, $type)) !== [],
            'enum' => static fn (array $of): bool => array_filter($of, static fn (mixed $known): bool => self::same($known, $value)) !== [],
            'const' => static fn (mixed $of): bool => self::same($of, $value),
        ] + match (true) {
            is_int($value), is_float($value) => [
                'minimum' => static fn (int|float $of): bool => $value >= $of,
                'maximum' => static fn (int|float $of): bool => $value <= $of,
                'exclusiveMinimum' => static fn (int|float $of): bool => $value > $of,
                'exclusiveMaximum' => static fn (int|float $of): bool => $value < $of,
                'multipleOf' => static fn (int|float $of): bool => self::isMultiple($value, $of),
            ],
            is_string($value) => [
                'minLength' => static fn (int $of): bool => mb_strlen($value, 'UTF-8') >= $of,
                'maxLength' => static fn (int $of): bool => mb_strlen($value, 'UTF-8') <= $of,
                'format' => static fn (string $of): bool => match ($of) {
                    'date' => self::isDay($value),
                    'date-time' => self::inUtc($value) !== null,
                    default => true,
                },
            ],
            $isList => [
                'minItems' => static fn (int $of): bool => count($value) >= $of,
                'maxItems' => static fn (int $of): bool => count($value) <= $of,
                'uniqueItems' => static fn (bool $of): bool => !$of || count(array_unique(array_map(self::canonical(...), $value))) === count($value),
            ],
            default => [],
        };
        foreach ($keeps as $word => $holds) {
            if (array_key_exists($word, $rule) && !$holds($rule[$word])) {
                return $word;
            }
        }

        return null;
    }

    private static function isType(mixed $value, string $type): bool
    {
        return match ($type) {
            'null' => $value === null,
            'array' => is_array($value) && array_is_list($value),
            'object' => $value instanceof \stdClass || (is_array($value) && !array_is_list($value)),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value && is_finite($value)),
            'string' => is_string($value),
            'number' => is_int($value) || is_float($value),
            default => is_bool($value),
        };
    }

    /** One text per JSON value. */
    private static function canonical(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) json_encode((float) $value);
        }
        if (is_array($value) && array_is_list($value)) {
            return '[' . implode(',', array_map(self::canonical(...), $value)) . ']';
        }
        if (is_array($value) || $value instanceof \stdClass) {
            $parts = [];
            foreach ((array) $value as $name => $part) {
                $parts[] = json_encode((string) $name) . ':' . self::canonical($part);
            }
            sort($parts, SORT_STRING);

            return '{' . implode(',', $parts) . '}';
        }

        return (string) json_encode($value);
    }

    /** As decimals, the way both are written: 0.3 is a multiple of 0.1, although its binary form is not. */
    private static function isMultiple(int|float $value, int|float $of): bool
    {
        [[$a, $x], [$b, $y]] = [self::decimal($value), self::decimal($of)];
        for (; $x < $y && $a !== 0; $x++) {
            if ($a % 10 !== 0) {
                return false;
            }
            $a = intdiv($a, 10);
        }
        // below 10^17, so ten times the rest is still an integer
        for ($rest = $a % $b; $x > $y && $rest !== 0; $x--) {
            $rest = $rest * 10 % $b;
        }

        return $rest === 0;
    }

    /** @return array{int, int} the digits of the shortest decimal form, and their power of ten */
    private static function decimal(int|float $value): array
    {
        [$digits, $power] = explode('E', strtoupper(is_finite((float) $value) ? sprintf('%s', json_encode((float) $value)) : '0')) + [1 => '0'];
        [$whole, $fraction] = explode('.', $digits) + [1 => ''];
        $all = ltrim($whole, '-') . $fraction;
        $short = rtrim($all, '0');

        return [(int) $short, (int) $power - strlen($fraction) + strlen($all) - strlen($short)];
    }
}
