<?php

declare(strict_types=1);

namespace App\Shared\Query;

/**
 * Runs one query of proposals 0008 and 0009 over the rows of its read model: binds the request to
 * the declared parameters (400 on a misfit), applies the FEEL constraints, matches the words of
 * `q`, counts the facets, sorts by the phone-book order and pages. The behaviour is defined by the
 * proposals, so it is computed here rather than by a store.
 */
final class QueryEngine
{
    private const PREFIX_CUTS = ['be', 'ge', 'ver', 'zer', 'ent', 'er', 'miss'];
    private const EARTH_RADIUS = 6371000.0;

    /** Word factors kept between requests; the whole memo is cleared when full. */
    public const FACTOR_LIMIT = 200_000;

    /** @var array<string, float> */
    private static array $factors = [];

    /**
     * @param array<string, mixed> $spec the query, as the generator compiled it
     * @param list<array{name: string, params: list<string>, fields: list<string>, test: \Closure}> $constraints
     * @param list<array<string, mixed>>|RowSource $rows the rows, or the store that hands out those a query needs
     * @param array<string, list<string>> $raw the request's query string, split
     * @return array<string, mixed>
     */
    public static function run(array $spec, array $constraints, array|RowSource $rows, array $raw): array
    {
        try {
            return self::answer($spec, $constraints, $rows, $raw);
        } catch (BadQuery $e) {
            $e->query = (string) $spec['query'];

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<array{name: string, params: list<string>, fields: list<string>, test: \Closure}> $constraints
     * @param list<array<string, mixed>>|RowSource $rows
     * @param array<string, list<string>> $raw
     * @return array<string, mixed>
     */
    private static function answer(array $spec, array $constraints, array|RowSource $rows, array $raw): array
    {
        $p = self::parseParams($spec, $raw);
        $applied = array_values(array_filter(
            $constraints,
            static fn (array $c): bool => array_diff($c['params'], array_keys($p)) === [],
        ));

        $filters = self::storeFilters($spec, $applied, $p);

        if ($spec['kind'] === 'one') {
            return self::one($spec, $applied, self::oneRows($spec, $rows, $p, $filters), $p);
        }

        $search = $spec['search'] ?? null;
        if ($search !== null && ($search['stemming'] ?? false)) {
            $search['synonyms'] = self::stemmedSynonyms($search['synonyms'] ?? []);
        }
        $words = null;
        if ($search !== null && isset($p['q']) && trim((string) $p['q']) !== '') {
            $words = self::queryWords($search, (string) $p['q']);
        }
        $order = self::storeOrder($spec, $applied, $filters, $words, $p);
        if ($order !== null && $rows instanceof PageSource) {
            $size = (int) $p['pageSize'];
            $skip = (int) $p['page'] - 1;

            return $rows->page($filters, $order, $size, $skip > intdiv(PHP_INT_MAX, $size) ? PHP_INT_MAX : $skip * $size);
        }
        $source = $rows;
        $slim = $search !== null && $source instanceof SlimSource && isset($spec['slim']);
        if ($slim && $words === null) {
            $answer = self::wordless($spec, $applied, $source, $p);
            if ($answer !== null) {
                return $answer;
            }
        }
        [$rows, $index] = $slim
            ? self::slimCandidates($search, $words, $source, $filters, $spec['slim'])
            : self::candidates($search, $words, $source, $filters);

        $scored = [];
        foreach ($rows as $candidate) {
            $row = $candidate instanceof SlimCandidate ? $candidate->row : $candidate;
            $hit = ['row' => $row, 'score' => 0.0, 'matchedIn' => [], 'distance' => null];
            if ($words !== null) {
                $stored = $candidate instanceof SlimCandidate ? self::storedOf($search, $candidate->words) : self::storedFor($search, $row);
                $match = self::match($search, (array) $index, $stored, $words);
                if ($match === null) {
                    continue;
                }
                $hit['score'] = $match['score'];
                $hit['matchedIn'] = $match['matchedIn'];
            }
            if (isset($p['near'])) {
                $hit['distance'] = self::distanceM($spec['geo'], $p['near'], $row);
            }
            $scored[] = $hit;
        }

        $matching = array_values(array_filter($scored, static fn (array $h): bool => self::passes($applied, $h['row'], $p)));
        $matching = self::sorted($spec, $matching, isset($p['sort']) ? (string) $p['sort'] : null);

        $size = (int) $p['pageSize'];
        $skip = (int) $p['page'] - 1;
        $page = array_slice($matching, $skip > intdiv(PHP_INT_MAX, $size) ? PHP_INT_MAX : $skip * $size, $size);
        if ($slim) {
            $page = self::wholePage($source, (string) $spec['key'], $page, static fn (array $row): bool => self::passes($applied, $row, $p)
                && ($words === null || self::match($search, (array) $index, self::storedFor($search, $row), $words) !== null));
        }

        $body = ['items' => array_map(static fn (array $h): array => $h['row'], $page), 'total' => count($matching)];
        if (($spec['facets'] ?? []) !== []) {
            $body['facets'] = self::facets($spec['facets'], $applied, $scored, $p);
        }
        $hasWords = $words !== null && $words !== [];
        if ($hasWords || isset($p['near'])) {
            $body['hits'] = array_map(static function (array $h): array {
                // every hit names its fields; with no words in q that list is empty
                $entry = ['matchedIn' => $h['matchedIn']];
                if ($h['distance'] !== null) {
                    $entry['distance'] = $h['distance'];
                }

                return $entry;
            }, $page);
        }

        return $body;
    }

    // ---- the selector's operators (0008 §2) ------------------------------------------

    public static function eq(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }

        return $a === $b;
    }

    public static function compare(mixed $a, mixed $b, string $op): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        $numeric = (is_int($a) || is_float($a)) && (is_int($b) || is_float($b));
        $c = $numeric ? $a <=> $b : strcmp((string) $a, (string) $b);

        return match ($op) {
            '<' => $c < 0,
            '<=' => $c <= 0,
            '>' => $c > 0,
            default => $c >= 0,
        };
    }

    public static function contains(mixed $list, mixed $value): bool
    {
        foreach (is_array($list) ? $list : [] as $item) {
            if (self::eq($item, $value)) {
                return true;
            }
        }

        return false;
    }

    public static function some(mixed $list, \Closure $predicate): bool
    {
        foreach (is_array($list) ? $list : [] as $item) {
            if ($predicate($item)) {
                return true;
            }
        }

        return false;
    }

    // ---- parameters (0008 §3, §5; 0009 §3, §6) ---------------------------------------

    /**
     * @param array<string, mixed> $spec
     * @param array<string, list<string>> $raw
     * @return array<string, mixed> the present parameters, typed
     */
    public static function parseParams(array $spec, array $raw): array
    {
        $declared = $spec['params'];
        if ($spec['kind'] === 'list') {
            $declared['page'] ??= ['type' => 'integer', 'minimum' => 1, 'default' => 1, 'hasDefault' => true];
            $declared['pageSize'] ??= ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50, 'hasDefault' => true];
        }
        foreach (array_keys($raw) as $key) {
            if (!array_key_exists((string) $key, $declared)) {
                throw new BadQuery((string) $key, 'is not a parameter of ' . $spec['query'], 'UNKNOWN_PARAMETER');
            }
        }

        $p = [];
        foreach ($declared as $name => $schema) {
            if (array_key_exists($name, $raw)) {
                $p[$name] = self::convert($name, $schema, $raw[$name]);
            } elseif ($schema['hasDefault'] ?? false) {
                $p[$name] = $schema['default'];
            } elseif ($schema['required'] ?? false) {
                throw new BadQuery($name, 'is required');
            }
        }

        if (isset($p['near'])) {
            $p['near'] = self::point((string) $p['near']);
        }
        if (isset($p['sort']) && !isset($p['near']) && in_array('distance', self::sortNames((string) $p['sort']), true)) {
            throw new BadQuery('near', 'sort by distance needs near', whole: true);
        }

        return $p;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $values
     */
    private static function convert(string $name, array $schema, array $values): mixed
    {
        if (($schema['type'] ?? 'string') === 'array') {
            $items = ['type' => $schema['items'] ?? 'string'];

            return array_map(static fn (string $v): mixed => self::scalar($name, $items, $v), $values);
        }
        if (count($values) > 1) {
            throw new BadQuery($name, 'takes one value');
        }

        return self::scalar($name, $schema, $values[0]);
    }

    /** @param array<string, mixed> $schema */
    private static function scalar(string $name, array $schema, string $value): mixed
    {
        $type = $schema['type'] ?? 'string';
        $typed = match ($type) {
            // digits past the integer range do not convert: they would wrap into a float
            'integer' => preg_match('/^-?\d+$/', $value) === 1 && is_numeric($value) && is_int($value + 0) ? (int) $value : throw new BadQuery($name, 'must be an integer'),
            'number' => is_numeric($value) && preg_match('/^\s|\s$/', $value) !== 1 ? $value + 0 : throw new BadQuery($name, 'must be a number'),
            'boolean' => match ($value) {
                'true' => true,
                'false' => false,
                default => throw new BadQuery($name, 'must be true or false'),
            },
            default => Text::nfc($value),
        };

        if (isset($schema['enum']) && !in_array($typed, $schema['enum'], true)) {
            throw new BadQuery($name, 'must be one of: ' . implode(' | ', array_map('strval', $schema['enum'])));
        }
        if (isset($schema['minimum']) && is_numeric($typed) && $typed < $schema['minimum']) {
            throw new BadQuery($name, 'must be at least ' . $schema['minimum']);
        }
        if (isset($schema['maximum']) && is_numeric($typed) && $typed > $schema['maximum']) {
            throw new BadQuery($name, 'must be at most ' . $schema['maximum']);
        }
        if (isset($schema['maxLength']) && is_string($typed) && mb_strlen($typed) > $schema['maxLength']) {
            throw new BadQuery($name, 'must be at most ' . $schema['maxLength'] . ' characters');
        }

        return $typed;
    }

    /** @return array{0: float, 1: float} */
    private static function point(string $near): array
    {
        if (preg_match('/^(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)$/', $near, $m) !== 1) {
            throw new BadQuery('near', 'must be a point <lat>,<lng>');
        }
        $lat = (float) $m[1];
        $lng = (float) $m[2];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new BadQuery('near', 'must lie within latitude -90 to 90 and longitude -180 to 180');
        }

        return [$lat, $lng];
    }

    // ---- constraints and one-row queries (0008 §1, §2, §5) ------------------------------

    /**
     * The store forms of the applied constraints. A facet counts the rows its own constraint
     * drops, so a constraint on a facet field stays with the engine.
     *
     * @param array<string, mixed> $spec
     * @param list<array<string, mixed>> $applied
     * @param array<string, mixed> $p
     * @return list<array{op: string, column: string, value: mixed}>
     */
    private static function storeFilters(array $spec, array $applied, array $p): array
    {
        $facets = array_keys($spec['facets'] ?? []);
        $out = [];
        foreach ($applied as $constraint) {
            $filter = $constraint['filter'] ?? null;
            if ($filter === null || array_intersect($constraint['fields'], $facets) !== [] || !array_key_exists($filter['param'], $p)) {
                continue;
            }
            $out[] = ['op' => $filter['op'], 'column' => $filter['column'], 'value' => $p[$filter['param']]];
        }

        return $out;
    }

    /**
     * The order a store answers a list in by itself, or null when the engine must see every row: words to
     * match, a distance, facets, or a constraint whose store form only narrows the rows down.
     *
     * @param array<string, mixed> $spec
     * @param list<array<string, mixed>> $applied
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @param list<string>|null $words
     * @param array<string, mixed> $p
     * @return list<array{column: string, desc: bool, text: bool}>|null
     */
    private static function storeOrder(array $spec, array $applied, array $filters, ?array $words, array $p): ?array
    {
        if ($words !== null || isset($p['near']) || ($spec['facets'] ?? []) !== [] || count($filters) !== count($applied)) {
            return null;
        }
        foreach ($applied as $constraint) {
            if (($constraint['filter']['exact'] ?? false) !== true) {
                return null;
            }
        }

        return $spec['storeSorts'][isset($p['sort']) ? (string) $p['sort'] : ''] ?? null;
    }

    /**
     * @param list<array{name: string, params: list<string>, fields: list<string>, test: \Closure}> $applied
     * @param array<string, mixed> $row
     * @param array<string, mixed> $p
     */
    private static function passes(array $applied, array $row, array $p): bool
    {
        foreach ($applied as $constraint) {
            if (!($constraint['test'])($row, $p)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The rows a one-row query reads: by its lookup column when the store can, else all of them.
     *
     * @param array<string, mixed> $spec
     * @param list<array<string, mixed>>|RowSource $rows
     * @param array<string, mixed> $p
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @return list<array<string, mixed>>
     */
    private static function oneRows(array $spec, array|RowSource $rows, array $p, array $filters): array
    {
        if (!$rows instanceof RowSource) {
            return $rows;
        }
        $lookup = $spec['lookup'] ?? null;
        if ($lookup === null) {
            return $filters === [] ? $rows->all() : $rows->matching($filters);
        }
        $value = $p[$lookup['param']] ?? null;
        if (!is_scalar($value)) {
            // an absent key matches nothing; an absent constraint parameter leaves every row
            return ($spec['keyLookup'] ?? null) !== null ? [] : $rows->all();
        }

        return $rows->whereEquals((string) $lookup['column'], (string) $value);
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<array{name: string, params: list<string>, fields: list<string>, test: \Closure}> $applied
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $p
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private static function one(array $spec, array $applied, array $rows, array $p): array
    {
        $lookup = $spec['keyLookup'] ?? null;
        $matching = [];
        foreach ($rows as $row) {
            $hit = $lookup !== null
                ? array_key_exists($lookup, $p) && (string) ($row[$spec['key']] ?? '') === (string) $p[$lookup]
                : self::passes($applied, $row, $p);
            if ($hit) {
                $matching[] = $row;
            }
        }
        usort($matching, static fn (array $a, array $b): int => strcmp((string) $a[$spec['key']], (string) $b[$spec['key']]));

        return ['items' => array_slice($matching, 0, 1), 'total' => count($matching)];
    }

    // ---- order (0008 §4; 0009 §4, §6) --------------------------------------------------

    /** @return list<string> */
    private static function sortNames(string $sort): array
    {
        return array_map(static fn (string $f): string => ltrim(trim($f), '-'), explode(',', $sort));
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<array<string, mixed>> $hits
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $spec, array $hits, ?string $sort): array
    {
        $keys = $sort !== null ? ($spec['sorts'][$sort] ?? []) : [];
        $key = $spec['key'];
        $copies = [];
        foreach ($keys as $k) {
            if ($k['kind'] === 'text') {
                foreach ($hits as $i => $h) {
                    $copies[$k['column']][$i] = Text::sortCopy((string) ($h['row'][$k['column']] ?? ''));
                }
            }
        }

        $order = array_keys($hits);
        usort($order, static function (int $i, int $j) use ($hits, $keys, $key, $copies): int {
            $a = $hits[$i];
            $b = $hits[$j];
            foreach ($keys as $k) {
                $c = match ($k['kind']) {
                    'relevance' => $b['score'] <=> $a['score'],
                    'distance' => $a['distance'] <=> $b['distance'],
                    'text' => strcmp($copies[$k['column']][$i], $copies[$k['column']][$j])
                        ?: strcmp((string) ($a['row'][$k['column']] ?? ''), (string) ($b['row'][$k['column']] ?? '')),
                    'number' => ($a['row'][$k['column']] ?? 0) <=> ($b['row'][$k['column']] ?? 0),
                    default => strcmp((string) ($a['row'][$k['column']] ?? ''), (string) ($b['row'][$k['column']] ?? '')),
                };
                if ($c !== 0) {
                    return ($k['desc'] ?? false) ? -$c : $c;
                }
            }

            return strcmp((string) ($a['row'][$key] ?? ''), (string) ($b['row'][$key] ?? ''));
        });

        return array_map(static fn (int $i): array => $hits[$i], $order);
    }

    // ---- facets (0009 §5) ----------------------------------------------------------------

    /**
     * @param array<string, string> $facets field => row key
     * @param list<array{name: string, params: list<string>, fields: list<string>, test: \Closure}> $applied
     * @param list<array<string, mixed>> $scored the rows that match q
     * @param array<string, mixed> $p
     * @return array<string, list<array{value: mixed, count: int}>>
     */
    private static function facets(array $facets, array $applied, array $scored, array $p): array
    {
        $out = [];
        foreach ($facets as $field => $column) {
            $others = array_values(array_filter($applied, static fn (array $c): bool => !in_array($field, $c['fields'], true)));
            $counts = [];
            foreach ($scored as $hit) {
                if (!self::passes($others, $hit['row'], $p)) {
                    continue;
                }
                foreach (self::facetValues($hit['row'][$column] ?? null) as $v) {
                    $counts[$v] = ($counts[$v] ?? 0) + 1;
                }
            }
            $out[$field] = self::facetList($counts);
        }

        return $out;
    }

    /**
     * The values a row counts for under a facet: a facet is a string or a list of strings (0009 E4),
     * so anything else in the stored value counts for nothing, and a value counts once per row.
     *
     * @return list<string>
     */
    private static function facetValues(mixed $value): array
    {
        return array_values(array_unique(array_filter(is_array($value) ? $value : [$value], is_string(...))));
    }

    /**
     * @param array<array-key, int> $counts
     * @return list<array{value: string, count: int}> most rows first, then by the value's bytes
     */
    private static function facetList(array $counts): array
    {
        $values = array_map('strval', array_keys($counts));
        usort($values, static fn (string $a, string $b): int => ($counts[$b] <=> $counts[$a]) ?: strcmp($a, $b));

        return array_map(static fn (string $v): array => ['value' => $v, 'count' => $counts[$v]], $values);
    }

    /**
     * A search without words over a store that answers every applied constraint exactly: the store
     * pages (or hands out the positions to rank by distance) and counts the facets itself. Null
     * when a constraint has no exact store form or the order has none.
     *
     * @param array<string, mixed> $spec
     * @param list<array<string, mixed>> $applied
     * @param array<string, mixed> $p
     * @return array<string, mixed>|null
     */
    private static function wordless(array $spec, array $applied, SlimSource $source, array $p): ?array
    {
        $exact = [];
        foreach ($applied as $constraint) {
            $filter = $constraint['filter'] ?? null;
            if ($filter === null || ($filter['exact'] ?? false) !== true || !array_key_exists($filter['param'], $p)) {
                return null;
            }
            $exact[] = ['constraint' => $constraint, 'filter' => ['op' => $filter['op'], 'column' => $filter['column'], 'value' => $p[$filter['param']]]];
        }
        $all = array_column($exact, 'filter');
        $sort = isset($p['sort']) ? (string) $p['sort'] : null;
        $size = (int) $p['pageSize'];
        $skip = (int) $p['page'] - 1;
        $offset = $skip > intdiv(PHP_INT_MAX, $size) ? PHP_INT_MAX : $skip * $size;

        if (!isset($p['near'])) {
            $order = $spec['storeSorts'][$sort ?? ''] ?? null;
            if ($order === null || !$source instanceof PageSource) {
                return null;
            }
            $body = $source->page($all, $order, $size, $offset);
            $page = null;
        } else {
            $key = (string) $spec['key'];
            $columns = [$key, $spec['geo']['lat'], $spec['geo']['lng']];
            foreach ($sort !== null ? ($spec['sorts'][$sort] ?? []) : [] as $k) {
                if (isset($k['column'])) {
                    $columns[] = (string) $k['column'];
                }
            }
            $columns = array_values(array_unique($columns));
            $leading = $sort !== null ? ($spec['sorts'][$sort][0] ?? null) : null;
            if (($leading['kind'] ?? null) === 'distance' && !($leading['desc'] ?? false)) {
                // only rows that can reach the page leave the store, ranked here as before
                $near = $source->nearest($columns, $all, $spec['geo'], $p['near'][0], $p['near'][1], $offset > PHP_INT_MAX - $size ? PHP_INT_MAX : $offset + $size);
                [$rows, $total] = [$near['rows'], $near['total']];
            } else {
                $rows = array_map(static fn (SlimCandidate $c): array => $c->row, $source->slim($columns, $all, null, []));
                $total = count($rows);
            }
            $hits = [];
            foreach ($rows as $row) {
                $hits[] = ['row' => $row, 'score' => 0.0, 'matchedIn' => [], 'distance' => self::distanceM($spec['geo'], $p['near'], $row)];
            }
            $ranked = self::sorted($spec, $hits, $sort);
            $page = self::wholePage($source, $key, array_slice($ranked, $offset, $size), static fn (array $row): bool => self::passes($applied, $row, $p));
            $body = ['items' => array_map(static fn (array $h): array => $h['row'], $page), 'total' => $total];
        }

        if (($spec['facets'] ?? []) !== []) {
            $asked = [];
            foreach ($spec['facets'] as $field => $column) {
                $asked[(string) $column] = array_values(array_column(array_filter($exact, static fn (array $e): bool => !in_array($field, $e['constraint']['fields'], true)), 'filter'));
            }
            $counts = $source->facetCounts($asked);
            $body['facets'] = [];
            foreach ($spec['facets'] as $field => $column) {
                $body['facets'][$field] = self::facetList($counts[(string) $column] ?? []);
            }
        }
        if ($page !== null) {
            $body['hits'] = array_map(static fn (array $h): array => ['matchedIn' => [], 'distance' => $h['distance']], $page);
        }

        return $body;
    }

    // ---- distance (0009 §6) --------------------------------------------------------------

    /**
     * @param array{lat: string, lng: string} $geo
     * @param array{0: float, 1: float} $near
     * @param array<string, mixed> $row
     */
    private static function distanceM(array $geo, array $near, array $row): int
    {
        $phi1 = deg2rad($near[0]);
        $phi2 = deg2rad((float) ($row[$geo['lat']] ?? 0));
        $dPhi = $phi2 - $phi1;
        $dLambda = deg2rad((float) ($row[$geo['lng']] ?? 0) - $near[1]);
        $a = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLambda / 2) ** 2;
        $d = 2 * self::EARTH_RADIUS * asin(sqrt(min(1.0, $a)));

        return (int) floor($d + 0.5);
    }

    // ---- words (0009 §1 to §4) -------------------------------------------------------------

    /**
     * @param array<string, list<string>> $synonyms
     * @return array<string, list<string>>
     */
    private static function stemmedSynonyms(array $synonyms): array
    {
        $out = [];
        foreach ($synonyms as $word => $others) {
            foreach ($others as $other) {
                $out[Text::stem((string) $word)][] = Text::stem($other);
            }
        }

        return $out;
    }

    /**
     * Each query word once, stemmed when the read model stems.
     *
     * @param array<string, mixed> $search
     * @return list<string>
     */
    private static function queryWords(array $search, string $q): array
    {
        $words = [];
        foreach (Text::words($q) as $word) {
            $word = ($search['stemming'] ?? false) ? Text::stem($word) : $word;
            if (!in_array($word, $words, true)) {
                $words[] = $word;
            }
        }

        return $words;
    }

    /**
     * The rows that can match the query words, and the vocabulary that prefix cutting consults. A
     * search store narrows them itself: per word the stored words it matches, then the rows holding one.
     *
     * @param array<string, mixed>|null $search
     * @param list<string>|null $words
     * @param list<array<string, mixed>>|RowSource $source
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @return array{0: list<array<string, mixed>>, 1: array{all: array<string, true>, branch: array<string, true>}|null}
     */
    private static function candidates(?array $search, ?array $words, array|RowSource $source, array $filters = []): array
    {
        $rows = static fn (): array => is_array($source) ? $source : ($filters === [] ? $source->all() : $source->matching($filters));
        if ($search === null || $words === null) {
            return [$rows(), null];
        }
        if (!$source instanceof SearchSource) {
            $all = $rows();

            return [$all, self::index($search, $all)];
        }

        $index = self::storeIndex($search, $source);
        $any = self::wordHits($search, $index, $words);

        return [$any === null || $any === [] ? [] : $source->withWords($any, $filters), $index];
    }

    /**
     * The slim candidates of a search store: the same rows `candidates` reads, with only the columns
     * the engine reads and, per search field, the stored words some query word can match.
     *
     * @param array<string, mixed> $search
     * @param list<string>|null $words
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @param list<string> $columns
     * @return array{0: list<SlimCandidate>, 1: array{all: array<string, true>, branch: array<string, true>}|null}
     */
    private static function slimCandidates(array $search, ?array $words, SlimSource $source, array $filters, array $columns): array
    {
        if ($words === null) {
            return [$source->slim($columns, $filters, null, []), null];
        }
        $index = self::storeIndex($search, $source);
        $any = self::wordHits($search, $index, $words);
        if ($any === null || $any === []) {
            return [[], $index];
        }

        return [$source->slim($columns, $filters, $any, array_values(array_unique(array_merge(...$any)))), $index];
    }

    /**
     * @param array<string, mixed> $search
     * @return array{all: array<string, true>, branch: array<string, true>}
     */
    private static function storeIndex(array $search, SearchSource $source): array
    {
        return [
            'all' => array_fill_keys($source->vocabulary(false), true),
            'branch' => ($search['branches'] ?? null) !== null ? array_fill_keys($source->vocabulary(true), true) : [],
        ];
    }

    /**
     * Per query word the stored words that earn it anything, or null when one of them earns nothing.
     *
     * @param array<string, mixed> $search
     * @param array{all: array<string, true>, branch: array<string, true>} $index
     * @param list<string> $words
     * @return list<list<string>>|null
     */
    private static function wordHits(array $search, array $index, array $words): ?array
    {
        $any = [];
        foreach ($words as $word) {
            $targets = self::targets($search, $index, $word);
            $hits = [];
            foreach (array_keys($index['all']) as $stored) {
                $stored = (string) $stored;
                foreach ($targets as [$target, , $fuzzy]) {
                    if (self::kind($search, $target, $stored, $fuzzy) > 0) {
                        $hits[] = $stored;
                        break;
                    }
                }
            }
            if ($hits === []) {
                return null;
            }
            $any[] = $hits;
        }

        return $any;
    }

    /**
     * The page's whole rows, read by key once the slim candidates are ranked. A row that is gone by now,
     * or was changed so it no longer matches, is left out; the total and the facets stay as they were scored.
     *
     * @param list<array<string, mixed>> $page
     * @param \Closure(array<string, mixed>): bool $matches whether a whole row still passes the filters and the words
     * @return list<array<string, mixed>>
     */
    private static function wholePage(SlimSource $source, string $key, array $page, \Closure $matches): array
    {
        if ($page === []) {
            return [];
        }
        $rows = $source->byKeys(array_map(static fn (array $h): string => (string) $h['row'][$key], $page));
        $out = [];
        foreach ($page as $hit) {
            $row = $rows[(string) $hit['row'][$key]] ?? null;
            if ($row !== null && $matches($row)) {
                $hit['row'] = $row;
                $out[] = $hit;
            }
        }

        return $out;
    }

    /**
     * The search columns a store keeps beside one row (1001 M14): its words, the first spellings of its
     * branch fields, and per search field the first and the second spellings, for slim candidates.
     *
     * @param array<string, mixed> $search the `search` entry of a query's spec
     * @param array<string, mixed> $row
     * @return array{_words: list<string>, _branch: list<string>, _wf: array<string, list<string>>, _ws: array<string, list<string>>}
     */
    public static function reindex(array $search, array $row): array
    {
        $words = self::rowWords($search, $row);

        return [
            '_words' => $words['words'],
            '_branch' => $words['branch'],
            '_wf' => array_map(static fn (array $f): array => $f[0], $words['fields']),
            '_ws' => array_map(static fn (array $f): array => $f[1], $words['fields']),
        ];
    }

    /**
     * The words a store keeps for one row: every stored word of the search fields, and the
     * first spellings of the branch fields. A `SearchSource` filters and builds its vocabulary on them.
     *
     * @param array<string, mixed> $search the `search` entry of a query's spec
     * @param array<string, mixed> $row
     * @return array{words: list<string>, branch: list<string>, fields: array<string, array{0: list<string>, 1: list<string>}>}
     */
    public static function rowWords(array $search, array $row): array
    {
        $words = [];
        $fields = [];
        foreach ($search['fields'] as $field) {
            $spellings = [[], []];
            foreach (self::stored($search, $row[$field['column']] ?? null) as [$word, $second]) {
                $words[$word] = true;
                $spellings[(int) $second][$word] = true;
            }
            $fields[$field['column']] = [array_map('strval', array_keys($spellings[0])), array_map('strval', array_keys($spellings[1]))];
        }
        $branch = [];
        foreach (array_values($search['branches'] ?? []) as $column) {
            foreach (self::stored($search, $row[$column] ?? null) as [$word, $second]) {
                if (!$second) {
                    $branch[$word] = true;
                }
            }
        }

        return [
            'words' => array_map('strval', array_keys($words)),
            'branch' => array_map('strval', array_keys($branch)),
            'fields' => $fields,
        ];
    }

    /**
     * The vocabulary of all search fields and of the branch fields, which prefix cutting consults.
     *
     * @param array<string, mixed> $search
     * @param list<array<string, mixed>> $rows
     * @return array{all: array<string, true>, branch: array<string, true>}
     */
    private static function index(array $search, array $rows): array
    {
        $index = ['all' => [], 'branch' => []];
        $branchColumns = array_values($search['branches'] ?? []);
        foreach ($rows as $row) {
            foreach ($search['fields'] as $field) {
                foreach (self::stored($search, $row[$field['column']] ?? null) as [$word]) {
                    $index['all'][$word] = true;
                }
            }
            foreach ($branchColumns as $column) {
                foreach (self::stored($search, $row[$column] ?? null) as [$word, $second]) {
                    if (!$second) {
                        $index['branch'][$word] = true;
                    }
                }
            }
        }

        return $index;
    }

    /**
     * The stored words of one field value: each word, and its second spelling flagged true.
     *
     * @param array<string, mixed> $search
     * @return list<array{0: string, 1: bool}>
     */
    private static function stored(array $search, mixed $value): array
    {
        $texts = is_array($value) ? $value : ($value === null ? [] : [$value]);
        $out = [];
        foreach ($texts as $text) {
            foreach (Text::storedWords((string) $text, (bool) ($search['second'] ?? true)) as [$word, $second]) {
                $stem = ($search['stemming'] ?? false) ? Text::stem(...) : static fn (string $w): string => $w;
                $out[] = [$stem($word), false];
                if ($second !== null) {
                    $out[] = [$stem($second), true];
                }
            }
        }

        return $out;
    }

    /**
     * The row's score and the fields a word matched in, or null when a query word matches nothing.
     *
     * @param array<string, mixed> $search
     * @param array<string, mixed> $index
     * @param array<string, list<array{0: string, 1: bool}>> $stored the row's stored words per search field
     * @param list<string> $words
     * @return array{score: float, matchedIn: list<string>}|null
     */
    private static function match(array $search, array $index, array $stored, array $words): ?array
    {
        if ($words === []) {
            return null;
        }
        $score = 0.0;
        $matched = [];
        foreach ($words as $word) {
            $candidates = self::targets($search, $index, $word);
            $best = 0.0;
            foreach ($search['fields'] as $field) {
                $points = 0.0;
                foreach ($candidates as [$candidate, $factor, $fuzzy]) {
                    foreach ($stored[$field['field']] as [$storedWord, $second]) {
                        $kind = self::kind($search, $candidate, $storedWord, $fuzzy);
                        if ($kind > 0) {
                            $points = max($points, $field['weight'] * $kind * $factor * ($second ? 0.5 : 1.0));
                        }
                    }
                }
                if ($points > 0) {
                    $best = max($best, $points);
                    if (!in_array($field['field'], $matched, true)) {
                        $matched[] = $field['field'];
                    }
                }
            }
            if ($best === 0.0) {
                return null;
            }
            $score += $best;
        }

        $order = array_map(static fn (array $f): string => $f['field'], $search['fields']);

        return ['score' => $score, 'matchedIn' => array_values(array_intersect($order, $matched))];
    }

    /**
     * What one query word looks for: itself, its synonyms (exact only) or, cut, a branch word.
     *
     * @param array<string, mixed> $search
     * @param array<string, mixed> $index
     * @return list<array{0: string, 1: float, 2: bool}> word, factor, whether prefix and typos count
     */
    private static function targets(array $search, array $index, string $word): array
    {
        $candidates = [[$word, 1.0, true]];
        foreach ($search['synonyms'][$word] ?? [] as $synonym) {
            $candidates[] = [(string) $synonym, 1.0, false];
        }
        // a word that no row stores may lose one verb prefix when the rest is a branch word
        if (($search['branches'] ?? null) !== null && !isset($index['all'][$word])) {
            foreach (self::PREFIX_CUTS as $cut) {
                $rest = substr($word, strlen($cut));
                if (str_starts_with($word, $cut) && $rest !== '' && isset($index['branch'][$rest])) {
                    return [[$rest, 0.5, true]];
                }
            }
        }

        return $candidates;
    }

    /**
     * @param array<string, mixed> $search
     * @param array<string, mixed> $row
     * @return array<string, list<array{0: string, 1: bool}>>
     */
    private static function storedFor(array $search, array $row): array
    {
        $out = [];
        foreach ($search['fields'] as $field) {
            $out[$field['field']] = self::stored($search, $row[$field['column']] ?? null);
        }

        return $out;
    }

    /**
     * The stored words a slim candidate brought along, per field: first spellings, then second ones.
     *
     * @param array<string, mixed> $search
     * @param array<string, array{0: list<string>, 1: list<string>}> $fields by search column
     * @return array<string, list<array{0: string, 1: bool}>>
     */
    private static function storedOf(array $search, array $fields): array
    {
        $out = [];
        foreach ($search['fields'] as $field) {
            $pairs = [];
            foreach ([false, true] as $second) {
                foreach ($fields[$field['column']][(int) $second] ?? [] as $word) {
                    $pairs[] = [(string) $word, $second];
                }
            }
            $out[$field['field']] = $pairs;
        }

        return $out;
    }

    /**
     * The share of the weight one stored word gives: 1 exact, 1/2 prefix, 1/4 typo, 0 none.
     *
     * @param array<string, mixed> $search
     */
    private static function kind(array $search, string $word, string $stored, bool $fuzzy): float
    {
        if ($word === $stored) {
            return 1.0;
        }
        if (!$fuzzy) {
            return 0.0;
        }
        // a factor depends only on the config and the two words, and both kinds of words recur across requests
        $key = ($search['prefix'] ?? '-') . '/' . implode(',', $search['typos'] ?? []) . "\0" . $word . "\0" . $stored;
        if (isset(self::$factors[$key])) {
            return self::$factors[$key];
        }
        if (count(self::$factors) >= self::FACTOR_LIMIT) {
            self::$factors = [];
        }

        return self::$factors[$key] = self::freshKind($search, $word, $stored);
    }

    /** @param array<string, mixed> $search */
    private static function freshKind(array $search, string $word, string $stored): float
    {
        $length = Text::length($word);
        $prefix = $search['prefix'] ?? null;
        if ($prefix !== null && $length >= $prefix && str_starts_with($stored, $word)) {
            return 0.5;
        }
        $typos = $search['typos'] ?? null;
        if ($typos !== null && $length >= $typos[0]) {
            $allowed = $length >= $typos[1] ? 2 : 1;
            if (abs(Text::length($stored) - $length) <= $allowed && Text::within($word, $stored, $allowed)) {
                return 0.25;
            }
        }

        return 0.0;
    }
}
