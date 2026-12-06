<?php

declare(strict_types=1);

namespace App\Shared\Query;

/**
 * The store forms of the constraints a query applies (`QuerySpec::filter` in the generator):
 * a SQL condition or a MongoDB filter that admits at least the rows the constraints admit.
 */
final class StoreFilter
{
    /**
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @param list<string> $columns the read model's columns; a filter on any other is refused
     * @return array{0: string, 1: list<string>} a condition (TRUE without filters) and its parameters
     */
    public static function sql(array $filters, array $columns): array
    {
        $where = [];
        $params = [];
        foreach ($filters as $filter) {
            $column = self::column($filter['column'], $columns);
            $value = $filter['value'];
            // PostgreSQL text holds no NUL, so a value with one matches no row (and would not bind)
            if (is_array($value)) {
                $value = array_values(array_filter($value, static fn (mixed $v): bool => !self::holdsNul($v)));
            } elseif (self::holdsNul($value)) {
                $where[] = 'FALSE';
                continue;
            }
            switch ($filter['op']) {
                case 'eq':
                    $where[] = $column . ' = ?';
                    $params[] = self::text($value);
                    break;
                case 'in':
                    $values = (array) $value;
                    $where[] = $values === [] ? 'FALSE' : $column . ' IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
                    array_push($params, ...array_map([self::class, 'text'], $values));
                    break;
                case 'has':
                    $where[] = $column . ' @> ?::jsonb';
                    $params[] = json_encode([$value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    break;
                case 'hasAny':
                    $values = (array) $value;
                    $where[] = $values === [] ? 'FALSE' : '(' . implode(' OR ', array_fill(0, count($values), $column . ' @> ?::jsonb')) . ')';
                    foreach ($values as $v) {
                        $params[] = json_encode([$v], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    }
                    break;
                default:
                    throw new \InvalidArgumentException('not a store filter: ' . $filter['op']);
            }
        }

        return [$where === [] ? 'TRUE' : implode(' AND ', $where), $params];
    }

    /**
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @param list<string> $columns
     * @return list<array<string, mixed>> one condition per filter, for `$and`
     */
    public static function mongo(array $filters, array $columns): array
    {
        $out = [];
        foreach ($filters as $filter) {
            $column = self::column($filter['column'], $columns);
            // an array field matches a value when one element equals it
            $out[] = match ($filter['op']) {
                'eq', 'has' => [$column => $filter['value']],
                'in', 'hasAny' => [$column => ['$in' => array_values((array) $filter['value'])]],
                default => throw new \InvalidArgumentException('not a store filter: ' . $filter['op']),
            };
        }

        return $out;
    }

    /** @param list<string> $columns */
    private static function column(string $column, array $columns): string
    {
        if (!in_array($column, $columns, true)) {
            throw new \InvalidArgumentException('not a column: ' . $column);
        }

        return $column;
    }

    private static function holdsNul(mixed $value): bool
    {
        return is_string($value) && str_contains($value, "\0");
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }
}
