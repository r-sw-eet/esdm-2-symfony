<?php

declare(strict_types=1);

namespace Esdm\Generator\Conformance;

/**
 * The pure steps of the conformance runner (../esdm-extensions/conformance/README.md): capture, normalize, compare.
 * JSON objects are stdClass, so an empty object stays apart from an empty list.
 */
final class ConformanceRules
{
    /** Canonical JSON: sorted object keys, the base of every comparison. */
    public static function canonical(mixed $value): string
    {
        if (is_array($value)) {
            return '[' . implode(',', array_map(self::canonical(...), $value)) . ']';
        }
        if ($value instanceof \stdClass) {
            $fields = (array) $value;
            ksort($fields, SORT_STRING);
            $parts = [];
            foreach ($fields as $key => $field) {
                $parts[] = self::json((string) $key) . ':' . self::canonical($field);
            }

            return '{' . implode(',', $parts) . '}';
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 2 ** 53) {
            return (string) (int) $value;
        }

        return self::json($value);
    }

    /**
     * @param list<mixed> $rows
     * @return list<mixed>
     */
    public static function sortRows(array $rows): array
    {
        usort($rows, static fn (mixed $a, mixed $b): int => strcmp(self::canonical($a), self::canonical($b)));

        return $rows;
    }

    /**
     * Whether an answer has what a polled step waits for: enough rows, and one with all values of `row_has`.
     *
     * @param array<string, mixed> $step
     */
    public static function hasRows(array $step, mixed $answer): bool
    {
        $rows = self::rowsOf($answer);
        if (count($rows) < ($step['min_rows'] ?? 1)) {
            return false;
        }
        $wanted = $step['row_has'] ?? [];
        $fits = static function (mixed $row) use ($wanted): bool {
            foreach ($wanted as $field => $value) {
                if (!is_object($row) || !property_exists($row, $field) || self::canonical($row->{$field}) !== self::canonical($value)) {
                    return false;
                }
            }

            return true;
        };

        return $wanted === [] || array_filter($rows, $fits) !== [];
    }

    /** @return list<mixed> the rows of a query answer: the `items` of an envelope, or a bare list */
    public static function rowsOf(mixed $answer): array
    {
        return is_array($answer) ? $answer : (is_array($answer->items ?? null) ? $answer->items : []);
    }

    /**
     * Step 4: the captures after a step. A POST without `capture` keeps its id under the name of the step.
     *
     * @param array<string, string> $captures
     * @param array<string, mixed> $step
     * @return array<string, string>
     */
    public static function capture(array $captures, array $step, mixed $answer): array
    {
        if (!isset($step['get'])) {
            $id = $answer instanceof \stdClass ? $answer->id ?? null : null;
            if (!is_string($id) || !isset($step['capture']) && in_array($id, $captures, true)) {
                return $captures;
            }

            return [$step['capture'] ?? $step['name'] => $id] + $captures;
        }
        if (!isset($step['capture'])) {
            return $captures;
        }
        foreach (self::sortRows(array_values(array_filter(self::rowsOf($answer), is_object(...)))) as $row) {
            $value = $row->{$step['capture_field'] ?? 'id'} ?? null;
            if (is_string($value) && !in_array($value, $captures, true)) {
                return [$step['capture'] => $value] + $captures;
            }
        }

        return $captures;
    }

    /**
     * Step 6: the body as the golden file holds it; `$sorted` says whether its query declares a sort (0008).
     *
     * @param array<string, string> $captures
     */
    public static function normalize(string $endpoint, bool $sorted, array $captures, mixed $body): mixed
    {
        $names = [];
        foreach ($captures as $name => $value) {
            $names[$value] = "\u{AB}{$name}\u{BB}";
        }
        if ($endpoint === 'GET _dev/events') {
            return array_map(static function (\stdClass $row) use ($names): \stdClass {
                $event = explode('.', (string) ($row->event ?? ''));

                return (object) [
                    'aggregate' => strtolower((string) ($row->aggregate ?? '')),
                    'aggregateId' => $names[$row->aggregate_id ?? ''] ?? $row->aggregate_id ?? null,
                    'event' => strtolower(str_replace('_', '-', (string) end($event))),
                    'playhead' => $row->playhead ?? null,
                    'payload' => self::mask($row->payload ?? null, $names),
                ];
            }, is_array($body) ? $body : []);
        }
        $masked = self::mask($body, $names);
        if (is_array($masked)) {
            return self::sortRows($masked);
        }
        if (!$sorted && is_array($masked->items ?? null)) {
            $masked->items = self::sortRows($masked->items);
        }

        return $masked;
    }

    /**
     * Step 7: every field that differs, matched by kind and key; a missing or extra record is never masked.
     *
     * @param list<\stdClass> $golden records of kind, key, status and body
     * @param list<\stdClass> $got
     * @param list<array{endpoint: string, field: string, targets?: list<string>}> $registry
     * @return array{passed: bool, divergences: list<array{record: string, field: string, golden: string, got: string, masked: bool}>}
     */
    public static function compare(array $golden, array $got, array $registry, string $target): array
    {
        $found = [];
        $keyed = static fn (array $records): array => array_column(array_map(static fn (\stdClass $r): array => [$r->kind . ' ' . $r->key, $r], $records), 1, 0);
        $answers = $keyed($got);
        foreach ($golden as $expected) {
            $answer = $answers[$expected->kind . ' ' . $expected->key] ?? null;
            if ($answer === null) {
                $found[] = ['record' => $expected->key, 'field' => 'record', 'golden' => 'present', 'got' => 'absent', 'masked' => false];
                continue;
            }
            $theirs = self::flat('', (object) ['status' => $expected->status, 'body' => $expected->body]);
            $mine = self::flat('', (object) ['status' => $answer->status, 'body' => $answer->body]);
            foreach (array_keys($theirs + $mine) as $field) {
                $a = $theirs[$field] ?? 'absent';
                $b = $mine[$field] ?? 'absent';
                if ($a !== $b) {
                    $masked = array_filter($registry, static fn (array $r): bool => (!isset($r['targets']) || in_array($target, $r['targets'], true))
                        && self::matches($r['endpoint'], $expected->key) && self::matches($r['field'], (string) $field)) !== [];
                    $found[] = ['record' => $expected->key, 'field' => (string) $field, 'golden' => $a, 'got' => $b, 'masked' => $masked];
                }
            }
        }
        foreach (array_diff_key($answers, $keyed($golden)) as $extra) {
            $found[] = ['record' => $extra->key, 'field' => 'record', 'golden' => 'absent', 'got' => 'present', 'masked' => false];
        }
        // stable, so a missing record stands before an extra one of the same key
        usort($found, static fn (array $a, array $b): int => strcmp($a['record'], $b['record']) ?: strcmp($a['field'], $b['field']));

        return ['passed' => array_filter($found, static fn (array $d): bool => !$d['masked']) === [], 'divergences' => $found];
    }

    /** @param array<string, string> $names */
    private static function mask(mixed $value, array $names): mixed
    {
        if (is_string($value)) {
            return $names[$value] ?? $value;
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $v): mixed => self::mask($v, $names), $value);
        }
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach ((array) $value as $key => $v) {
                $camel = preg_replace_callback('/_([a-z0-9])/', static fn (array $m): string => strtoupper($m[1]), (string) $key);
                $out->{$camel} = self::mask($v, $names);
            }

            return $out;
        }

        return $value;
    }

    /** @return array<string, string> the canonical text of every leaf by its path */
    private static function flat(string $prefix, mixed $value): array
    {
        $fields = (array) $value;
        if (!is_array($value) && !$value instanceof \stdClass || $fields === []) {
            return [$prefix => self::canonical($value)];
        }
        $out = [];
        foreach ($fields as $key => $v) {
            $out += self::flat(is_array($value) ? "{$prefix}[{$key}]" : ($prefix === '' ? (string) $key : "{$prefix}.{$key}"), $v);
        }

        return $out;
    }

    private static function matches(string $pattern, string $text): bool
    {
        return preg_match('/^' . strtr(preg_quote($pattern, '/'), ['\*' => '.*', '\?' => '.']) . '$/Dsu', $text) === 1;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
