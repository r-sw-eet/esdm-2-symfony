<?php

declare(strict_types=1);

namespace App\Shared\Query;

use App\Shared\Feel\Feel;
use App\Shared\Rows\Rows;
use App\Shared\Values\Values;
use MongoDB\Collection;

/**
 * Answers the queries of proposals 0008 and 0009 from the read store: the store filters, orders, pages and
 * counts; only a search scores here, over the rows that hold a word of it.
 *
 * @phpstan-type Constraint array{name: string, params: list<string>, fields: list<string>, filter: \Closure}
 * @phpstan-type QueryWord array{word: string, synonyms: list<string>, factor: float}
 * @phpstan-type Scored array{doc: array<string, mixed>, score: float, matchedIn: list<string>, distance: int|null}
 */
final class QueryEngine
{
    private const PREFIX_CUTS = ['be', 'ge', 'ver', 'zer', 'ent', 'er', 'miss'];
    private const EARTH_RADIUS = 6371000.0;

    /** Word factors kept between requests; the whole memo is cleared when full. */
    public const FACTOR_LIMIT = 200_000;

    /** Ranked rows that surely fit into one document of MongoDB (16 MB). */
    private const ONE_DOCUMENT_ROWS = 10_000;
    /** Farther than any point of the earth, in meters: a row without a point comes after all others. */
    private const NO_POINT = 1e9;

    /** @var array<string, float> */
    private static array $factors = [];

    /**
     * @param array<string, mixed> $spec the query, as the generator compiled it
     * @param list<Constraint> $constraints
     * @param array<string, list<string>> $raw the query string of the request, split
     * @return array<string, mixed>
     */
    public static function run(array $spec, array $constraints, Collection $rows, array $raw): array
    {
        try {
            $p = self::parseParams($spec, $raw);
        } catch (BadQuery $e) {
            $e->query = (string) $spec['query'];

            throw $e;
        }
        $answer = $spec['search'] !== null && $spec['kind'] === 'list'
            ? self::search($spec, $constraints, $rows, $p)
            : self::page($spec, $constraints, $rows, $p);
        // the declared columns in their order; what the store keeps beside them stays there
        $nothing = array_fill_keys($spec['columns'], null);
        $answer['items'] = array_map(static fn (array $doc): array => array_replace($nothing, array_intersect_key($doc, $nothing)), $answer['items']);

        return $answer;
    }

    /**
     * @param array<string, mixed> $spec
     * @param list<Constraint> $constraints
     * @param array<string, mixed> $p
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private static function page(array $spec, array $constraints, Collection $rows, array $p): array
    {
        $key = (string) $spec['key'];
        $filter = $spec['keyLookup'] === null ? self::filter($constraints, $p)
            : (array_key_exists($spec['keyLookup'], $p) ? [$key => $p[$spec['keyLookup']]] : []);
        $columns = ['_id' => 0] + array_fill_keys($spec['columns'], 1);
        if ($spec['kind'] === 'one') {
            // the count of every match beside the row: an ambiguous key shows as a total above 1
            return Rows::page($rows, $filter, [$key => 1], 1, 0, $columns);
        }

        return Rows::page($rows, $filter, self::order(self::sortKeys($spec, $p), $key), (int) $p['pageSize'], self::offset($p), $columns);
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
        $given = array_map(strval(...), array_keys($raw));
        sort($given, SORT_STRING);
        foreach ($given as $key) {
            if (!array_key_exists($key, $declared)) {
                throw new BadQuery($key, 'is not a parameter of ' . $spec['query'], 'UNKNOWN_PARAMETER');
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
        if (isset($p['sort']) && !isset($p['near']) && in_array('distance', array_column($spec['sorts'][$p['sort']] ?? [], 'kind'), true)) {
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
            $items = ['type' => $schema['items'] ?? 'string'] + $schema;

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
            'integer' => self::integer($name, $value),
            'number' => preg_match('/^-?(0|[1-9]\d*)(\.\d+)?([eE][-+]?\d+)?$/D', $value) === 1 && is_finite((float) $value)
                ? (float) $value + 0.0
                : throw new BadQuery($name, 'must be a number'),
            'boolean' => match ($value) {
                'true' => true,
                'false' => false,
                default => throw new BadQuery($name, 'must be true or false'),
            },
            default => match ($schema['format'] ?? null) {
                'date' => Values::isDay($value) ? $value : throw new BadQuery($name, 'must be a date like 2026-01-31'),
                'date-time' => Values::inUtc($value) ?? throw new BadQuery($name, 'must be a date-time with a time zone'),
                default => Text::nfc($value),
            },
        };

        if (isset($schema['minimum']) && is_numeric($typed) && $typed < $schema['minimum']) {
            throw new BadQuery($name, 'must be at least ' . $schema['minimum']);
        }
        if (isset($schema['maximum']) && is_numeric($typed) && $typed > $schema['maximum']) {
            throw new BadQuery($name, 'must be at most ' . $schema['maximum']);
        }
        if (isset($schema['maxLength']) && is_string($typed) && mb_strlen($typed) > $schema['maxLength']) {
            throw new BadQuery($name, 'must be at most ' . $schema['maxLength'] . ' characters');
        }
        if (isset($schema['enum']) && !Feel::within($typed, $schema['enum'])) {
            throw new BadQuery($name, 'must be one of: ' . implode(' | ', array_map(strval(...), $schema['enum'])));
        }

        return $typed;
    }

    private static function integer(string $name, string $value): int
    {
        if (preg_match('/^-?(0|[1-9]\d*)$/D', $value) !== 1) {
            throw new BadQuery($name, 'must be an integer');
        }
        // digits beyond the range of an integer give its end; only a page may be that far, and it is empty (0008 section 5)
        $number = (int) $value;
        if ($name !== 'page' && abs((float) $value) >= 2 ** 53) {
            throw new BadQuery($name, 'must be an integer');
        }

        return $number;
    }

    /** @return array{0: float, 1: float} */
    private static function point(string $near): array
    {
        if (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/D', $near, $m) !== 1) {
            throw new BadQuery('near', 'must be a point <lat>,<lng>');
        }
        $lat = (float) $m[1];
        $lng = (float) $m[2];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new BadQuery('near', 'must lie within latitude -90 to 90 and longitude -180 to 180');
        }

        return [$lat, $lng];
    }

    // ---- filter and order of the store (0008 §2, §4) ----------------------------------

    /**
     * The filter of every constraint whose parameters are all present; a facet leaves out those on its own field.
     *
     * @param list<Constraint> $constraints
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function filter(array $constraints, array $p, ?string $except = null): array
    {
        $filter = [];
        foreach ($constraints as $constraint) {
            if (array_diff($constraint['params'], array_keys($p)) === [] && ($except === null || !in_array($except, $constraint['fields'], true))) {
                $filter = Rows::both($filter, $constraint['filter']($p));
            }
        }

        return $filter;
    }

    /**
     * What a comparison of a parameter with a literal leaves: every row, or none (0008 §2).
     *
     * @return array<string, mixed>
     */
    public static function given(bool $holds): array
    {
        return ['_id' => ['$exists' => $holds]];
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $p
     * @return list<array{kind: string, field: string, desc: bool}>
     */
    private static function sortKeys(array $spec, array $p): array
    {
        return $spec['sorts'][$p['sort'] ?? ''] ?? [];
    }

    /**
     * The sort copy of a text, then its bytes, then the key.
     *
     * @param list<array{kind: string, field: string, desc: bool}> $keys
     * @return array<string, int>
     */
    private static function order(array $keys, string $key): array
    {
        $order = [];
        foreach ($keys as $k) {
            if ($k['kind'] === 'relevance' || $k['kind'] === 'distance') {
                continue;
            }
            if ($k['kind'] === 'text') {
                $order['_sort.' . $k['field']] ??= $k['desc'] ? -1 : 1;
            }
            $order[$k['field']] ??= $k['desc'] ? -1 : 1;
        }

        return $order + [$key => 1];
    }

    /** @param array<string, mixed> $p */
    private static function offset(array $p): int
    {
        $pages = (int) $p['page'] - 1;

        return $pages > intdiv(Rows::MAX_ROWS, (int) $p['pageSize']) ? Rows::MAX_ROWS : $pages * (int) $p['pageSize'];
    }

    // ---- the search (0009) -------------------------------------------------------------

    /**
     * @param array<string, mixed> $spec
     * @param list<Constraint> $constraints
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function search(array $spec, array $constraints, Collection $rows, array $p): array
    {
        $search = $spec['search'];
        $key = (string) $spec['key'];
        $facets = $spec['facets'];
        $keys = self::sortKeys($spec, $p);
        $near = $p['near'] ?? null;
        $blank = trim((string) ($p['q'] ?? '')) === '';
        $filter = self::filter($constraints, $p);
        $counts = [];
        foreach ($blank ? $facets : [] as $facet) {
            $counts['facet ' . $facet] = self::facetCounts($facet, self::filter($constraints, $p, $facet));
        }

        if ($blank && $near === null) {
            // no words and no distance: every row scores alike, so the store orders, pages and counts
            [$page, $read] = Rows::pageBeside($rows, $filter, self::order($keys, $key), (int) $p['pageSize'], self::offset($p), ['_id' => 0], $counts);

            return $page + self::facets($facets, $read);
        }
        $leading = array_values(array_filter($keys, static fn (array $k): bool => $k['kind'] !== 'relevance'))[0] ?? null;
        if ($blank && ($leading['kind'] ?? null) === 'distance') {
            [$ranked, $total, $read] = self::nearest($rows, $spec, $filter, $keys, $near, self::offset($p) + (int) $p['pageSize'], $counts);
            $answer = ['total' => $total] + self::ranked($spec, $p, self::scored($search, $ranked, null), $keys) + self::facets($facets, $read);

            return self::wholePage($rows, $key, $answer, $filter);
        }

        $words = null;
        $hits = [];
        if (!$blank) {
            $stored = (new Vocabulary($rows, $key, $search))->words();
            $words = self::queryWords($search, (string) $p['q'], $stored, $rows);
            $hits = self::wordHits($search, $words, $stored);
            if ($hits === null) {
                return self::ranked($spec, $p, [], $keys, $words !== []) + ($facets === [] ? [] : ['facets' => array_fill_keys($facets, [])]);
            }
        }
        $held = self::holding($search, $hits);
        $slim = self::wordsProjection($search, $hits);

        // the candidates have only what scoring, order and facets read; the rows of the page come whole afterwards
        $read = [$key, ...array_filter(array_column($keys, 'field')), ...($near === null ? [] : $spec['geo']), ...($blank ? [] : $facets)];
        $candidates = ['rows' => Rows::candidates($held, $filter, array_fill_keys($read, 1) + $slim)];
        foreach ($blank ? [] : $facets as $facet) {
            $own = self::filter($constraints, $p, $facet);
            if ($own !== $filter) {
                $candidates['facet ' . $facet] = Rows::candidates($held, $own, [$facet => 1] + $slim);
            }
        }
        $found = Rows::together($rows, $candidates + $counts);
        $scored = self::scored($search, $found['rows'], $words);
        $answer = self::ranked($spec, $p, $scored, $keys, ($words ?? []) !== []) + self::facets($blank ? $facets : [], $found);
        foreach ($blank ? [] : $facets as $facet) {
            $of = $found['facet ' . $facet] ?? null;
            $answer['facets'][$facet] = self::counted($of === null ? $scored : self::scored($search, $of, $words), $facet);
        }

        return self::wholePage($rows, $key, $answer, Rows::both($held, $filter));
    }

    /**
     * The page of the scored rows in order, with the matched fields and distances beside it.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $p
     * @param list<Scored> $scored
     * @param list<array{kind: string, field: string, desc: bool}> $keys
     * @return array<string, mixed>
     */
    private static function ranked(array $spec, array $p, array $scored, array $keys, bool $words = false): array
    {
        $near = $p['near'] ?? null;
        if ($near !== null) {
            [$lat, $lng] = $spec['geo'];
            foreach ($scored as &$s) {
                [$y, $x] = [$s['doc'][$lat] ?? null, $s['doc'][$lng] ?? null];
                $s['distance'] = (is_int($y) || is_float($y)) && (is_int($x) || is_float($x)) ? self::distanceM($near[0], $near[1], (float) $y, (float) $x) : null;
            }
            unset($s);
        }
        $copies = [];
        foreach ($keys as $n => $k) {
            foreach ($k['kind'] === 'text' ? $scored : [] as $i => $s) {
                $copies[$n][$i] = Text::sortCopy((string) ($s['doc'][$k['field']] ?? ''));
            }
        }
        $order = array_keys($scored);
        usort($order, static function (int $i, int $j) use ($scored, $keys, $copies, $spec): int {
            [$a, $b] = [$scored[$i], $scored[$j]];
            foreach ($keys as $n => $k) {
                $compared = match ($k['kind']) {
                    'relevance' => $b['score'] <=> $a['score'],
                    'distance' => ($a['distance'] ?? PHP_INT_MAX) <=> ($b['distance'] ?? PHP_INT_MAX),
                    'text' => strcmp($copies[$n][$i], $copies[$n][$j]) ?: self::compared($a['doc'][$k['field']] ?? null, $b['doc'][$k['field']] ?? null),
                    default => self::compared($a['doc'][$k['field']] ?? null, $b['doc'][$k['field']] ?? null),
                };
                if ($compared !== 0) {
                    return $k['desc'] ? -$compared : $compared;
                }
            }

            return self::compared($a['doc'][$spec['key']], $b['doc'][$spec['key']]);
        });
        $page = array_map(static fn (int $i): array => $scored[$i], array_slice($order, self::offset($p), (int) $p['pageSize']));
        $answer = ['items' => array_column($page, 'doc'), 'total' => count($scored)];
        if ($words || $near !== null) {
            $answer['hits'] = array_map(static fn (array $s): array => ['matchedIn' => $s['matchedIn']] + ($s['distance'] === null ? [] : ['distance' => $s['distance']]), $page);
        }

        return $answer;
    }

    private static function compared(mixed $a, mixed $b): int
    {
        return is_string($a) || is_string($b) ? strcmp((string) $a, (string) $b) : $a <=> $b;
    }

    /**
     * The rows of the page, read whole. A row that is gone by now, or that the filter and the words no longer let
     * in, leaves the page with its hit; total and facets stay as scored.
     *
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $admits
     * @return array<string, mixed>
     */
    private static function wholePage(Collection $rows, string $key, array $answer, array $admits): array
    {
        $keys = array_column($answer['items'], $key);
        if ($keys === []) {
            return $answer;
        }
        $whole = [];
        foreach (Rows::aggregate($rows, Rows::candidates([$key => ['$in' => $keys]], $admits, [])) as $doc) {
            $whole[(string) $doc[$key]] = $doc;
        }
        $kept = array_filter($keys, static fn (mixed $k): bool => isset($whole[(string) $k]));
        $answer['items'] = array_map(static fn (mixed $k): array => $whole[(string) $k], array_values($kept));
        if (isset($answer['hits'])) {
            $answer['hits'] = array_values(array_intersect_key($answer['hits'], $kept));
        }

        return $answer;
    }

    /**
     * The rows that can be among the first `$reach` by distance, and the count of all. The store ranks by a distance
     * within a meter of ours, so two meters more are read and ranked here.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $filter
     * @param list<array{kind: string, field: string, desc: bool}> $keys
     * @param array{0: float, 1: float} $near
     * @param array<string, list<array<string, mixed>>> $counts read beside the rows
     * @return array{0: list<array<string, mixed>>, 1: int, 2: array<string, list<array<string, mixed>>>}
     */
    private static function nearest(Collection $rows, array $spec, array $filter, array $keys, array $near, int $reach, array $counts): array
    {
        [$lat, $lng] = $spec['geo'];
        $isPoint = ['$and' => [['$isNumber' => '$' . $lat], ['$isNumber' => '$' . $lng]]];
        $measure = ['$addFields' => ['_reach' => ['$cond' => [$isPoint, self::storeDistance($near, $lat, $lng), self::NO_POINT]]]];
        $slim = ['_id' => 0] + array_fill_keys([(string) $spec['key'], $lat, $lng, '_reach', ...array_filter(array_column($keys, 'field'))], 1);
        $match = ['$match' => (object) $filter];
        $reach = min($reach, Rows::MAX_ROWS);
        $counted = [];
        for ($limit = $reach + 32; ; $limit *= 2) {
            // the ranked rows and the count from one read, so a row projected meanwhile is in both or neither
            if ($limit > self::ONE_DOCUMENT_ROWS) {
                // every row has the count, since a list of this length does not fit into one document
                $count = ['$count' => (object) [], 'window' => ['documents' => ['unbounded', 'unbounded']]];
                $read = Rows::together($rows, ['near' => [
                    $match,
                    $measure,
                    ['$project' => $slim],
                    ['$setWindowFields' => ['sortBy' => ['_reach' => 1], 'output' => ['_total' => $count]]],
                    ['$limit' => $limit],
                ]] + $counts);
                $ranked = $read['near'];
                $total = (int) ($ranked[0]['_total'] ?? 0);
            } else {
                $read = Rows::together($rows, ['near' => [$match, ['$facet' => [
                    'items' => [$measure, ['$sort' => ['_reach' => 1]], ['$limit' => $limit], ['$project' => $slim]],
                    'total' => [['$count' => 'n']],
                ]], Rows::EACH_ITEM]] + $counts);
                ['items' => $ranked, 'total' => $total] = Rows::pageIn($read['near']);
            }
            $counted += $read;
            $counts = [];
            $cut = count($ranked) >= $reach ? $ranked[$reach - 1]['_reach'] + 2 : INF;
            if (count($ranked) < $limit || $ranked[$limit - 1]['_reach'] > $cut) {
                return [array_values(array_filter($ranked, static fn (array $r): bool => $r['_reach'] <= $cut)), $total, $counted];
            }
        }
    }

    /**
     * The haversine distance in meters as a store expression, unrounded, for ranking candidates only.
     *
     * @param array{0: float, 1: float} $near
     * @return array<string, mixed>
     */
    private static function storeDistance(array $near, string $lat, string $lng): array
    {
        $rad = M_PI / 180;
        $half = static fn (string $field, float $at): array => ['$sin' => ['$divide' => [['$multiply' => [['$subtract' => ['$' . $field, $at]], $rad]], 2]]];
        $a = ['$add' => [
            ['$pow' => [$half($lat, $near[0]), 2]],
            ['$multiply' => [cos($near[0] * $rad), ['$cos' => ['$multiply' => ['$' . $lat, $rad]]], ['$pow' => [$half($lng, $near[1]), 2]]]],
        ]];

        return ['$multiply' => [2 * self::EARTH_RADIUS, ['$asin' => ['$sqrt' => ['$min' => [1, $a]]]]]];
    }

    /** The haversine distance in whole meters. */
    public static function distanceM(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $a = sin(($phi2 - $phi1) / 2) ** 2 + cos($phi1) * cos($phi2) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return (int) floor(2 * self::EARTH_RADIUS * asin(sqrt(min(1.0, $a))) + 0.5);
    }

    // ---- facets (0009 §5) ----------------------------------------------------------------

    /**
     * Per facet value the rows the filter lets in; a row counts a value once.
     *
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    private static function facetCounts(string $facet, array $filter): array
    {
        $field = '$' . $facet;
        $isText = static fn (string $value): array => ['$eq' => [['$type' => $value], 'string']];

        return [
            ['$match' => (object) $filter],
            ['$project' => ['_id' => 0, 'v' => ['$cond' => [
                ['$isArray' => $field],
                ['$setUnion' => [['$filter' => ['input' => $field, 'cond' => $isText('$$this')]]]],
                ['$cond' => [$isText($field), [$field], []]],
            ]]]],
            ['$unwind' => '$v'],
            ['$group' => ['_id' => '$v', 'count' => ['$sum' => 1]]],
        ];
    }

    /**
     * @param list<string> $facets
     * @param array<string, list<array<string, mixed>>> $read
     * @return array{facets?: array<string, list<array{value: string, count: int}>>}
     */
    private static function facets(array $facets, array $read): array
    {
        $out = [];
        foreach ($facets as $facet) {
            $out[$facet] = self::facetList(array_map(intval(...), array_column($read['facet ' . $facet], 'count', '_id')));
        }

        return $out === [] ? [] : ['facets' => $out];
    }

    /**
     * @param list<Scored> $scored
     * @return list<array{value: string, count: int}>
     */
    private static function counted(array $scored, string $facet): array
    {
        $counts = [];
        foreach ($scored as $s) {
            $value = $s['doc'][$facet] ?? null;
            foreach (array_unique(array_filter(is_array($value) ? $value : [$value], is_string(...))) as $text) {
                $counts[$text] = ($counts[$text] ?? 0) + 1;
            }
        }

        return self::facetList($counts);
    }

    /**
     * @param array<array-key, int> $counts
     * @return list<array{value: string, count: int}>
     */
    private static function facetList(array $counts): array
    {
        $list = array_map(static fn (int|string $value, int $count): array => ['value' => (string) $value, 'count' => $count], array_keys($counts), $counts);
        usort($list, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['value'], $b['value']));

        return $list;
    }

    // ---- words (0009 §1 to §4) -------------------------------------------------------------

    /**
     * The fields the store keeps beside a row: the sort copies, and the words of each search field.
     *
     * @param array<string, mixed> $row
     * @param list<string> $sorted
     * @param array<string, mixed>|null $search
     * @return array<string, mixed>
     */
    public static function reindex(array $row, array $sorted, ?array $search): array
    {
        $out = [];
        foreach ($sorted as $field) {
            $out['_sort'][$field] = Text::sortCopy((string) ($row[$field] ?? ''));
        }
        foreach ($search['fields'] ?? [] as $field) {
            $value = $row[$field['field']] ?? [];
            $texts = array_map(static fn (mixed $v): string => (string) $v, is_array($value) ? $value : [$value]);
            $out['_words'][$field['field']] = self::stored($search, $texts, Text::words(...));
            $out['_second'][$field['field']] = $search['second'] ? self::stored($search, $texts, Text::secondWords(...)) : [];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $search
     * @param list<string> $texts
     * @param \Closure(string): list<string> $words
     * @return list<string>
     */
    private static function stored(array $search, array $texts, \Closure $words): array
    {
        return self::stemmed($search, array_merge([], ...array_map($words, $texts)));
    }

    /**
     * @param array<string, mixed> $search
     * @param list<string> $words
     * @return list<string> each once
     */
    private static function stemmed(array $search, array $words): array
    {
        return array_values(array_unique($search['stemming'] ? array_map(Text::stem(...), $words) : $words));
    }

    /**
     * The words of the visitor, each once, after stemming, synonyms and prefix cutting.
     *
     * @param array<string, mixed> $search
     * @param list<string> $stored
     * @return list<QueryWord>
     */
    private static function queryWords(array $search, string $q, array $stored, Collection $rows): array
    {
        $synonyms = [];
        foreach ($search['synonyms'] as $word => $others) {
            [$left] = self::stemmed($search, [(string) $word]);
            foreach ($others as $other) {
                [$right] = self::stemmed($search, [$other]);
                $synonyms[$left][$right] = true;
                $synonyms[$right][$left] = true;
            }
        }
        $known = $search['branches'] === null ? [] : array_fill_keys($stored, true);
        $branch = null;
        $out = [];
        foreach (self::stemmed($search, Text::words($q)) as $word) {
            $factor = 1.0;
            if ($search['branches'] !== null && !isset($known[$word])) {
                $branch ??= self::branchWords($search, $rows);
                foreach (self::PREFIX_CUTS as $prefix) {
                    if (str_starts_with($word, $prefix) && isset($branch[substr($word, strlen($prefix))])) {
                        [$word, $factor] = [substr($word, strlen($prefix)), 0.5];
                        break;
                    }
                }
            }
            $out[] = ['word' => $word, 'synonyms' => array_map('strval', array_keys($synonyms[$word] ?? [])), 'factor' => $factor];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $search
     * @return array<array-key, true>
     */
    private static function branchWords(array $search, Collection $rows): array
    {
        $words = [];
        foreach ($search['branches'] as $field) {
            foreach (Rows::distinct($rows, $field) as $text) {
                $words += array_fill_keys(self::stemmed($search, Text::words($text)), true);
            }
        }

        return $words;
    }

    /**
     * Per query word the stored words that earn it anything; null when one of them earns nothing.
     *
     * @param array<string, mixed> $search
     * @param list<QueryWord> $words
     * @param list<string> $stored
     * @return list<list<string>>|null
     */
    private static function wordHits(array $search, array $words, array $stored): ?array
    {
        $out = [];
        foreach ($words as $word) {
            $hits = array_values(array_filter($stored, static fn (string $s): bool => self::factor($search, $word, $s) > 0));
            if ($hits === []) {
                return null;
            }
            $out[] = $hits;
        }

        return $out === [] ? null : $out;
    }

    /**
     * The rows that hold a hit of every query word: exactly those scoring lets in.
     *
     * @param array<string, mixed> $search
     * @param list<list<string>> $hits
     * @return array<string, mixed>
     */
    private static function holding(array $search, array $hits): array
    {
        $filter = [];
        foreach ($hits as $words) {
            $any = [];
            foreach ($search['fields'] as $field) {
                $any[] = ['_words.' . $field['field'] => ['$in' => $words]];
                $any[] = ['_second.' . $field['field'] => ['$in' => $words]];
            }
            $filter = Rows::both($filter, ['$or' => $any]);
        }

        return $filter;
    }

    /**
     * Only the stored words that earn a query word anything leave the store.
     *
     * @param array<string, mixed> $search
     * @param list<list<string>> $hits
     * @return array<string, mixed>
     */
    private static function wordsProjection(array $search, array $hits): array
    {
        $wanted = array_values(array_unique(array_merge([], ...$hits)));
        $out = [];
        foreach ($wanted === [] ? [] : $search['fields'] as $field) {
            foreach (['_words', '_second'] as $part) {
                $path = '$' . $part . '.' . $field['field'];
                $out[$part][$field['field']] = ['$filter' => ['input' => ['$ifNull' => [$path, []]], 'cond' => ['$in' => ['$$this', $wanted]]]];
            }
        }

        return $out;
    }

    /**
     * The rows in which every query word matches, with their scores; without words every row with 0.
     *
     * @param array<string, mixed> $search
     * @param list<array<string, mixed>> $docs
     * @param list<QueryWord>|null $words
     * @return list<Scored>
     */
    private static function scored(array $search, array $docs, ?array $words): array
    {
        $out = [];
        foreach ($docs as $doc) {
            $score = 0.0;
            $matched = [];
            foreach ($words ?? [] as $word) {
                $best = 0.0;
                foreach ($search['fields'] as $field) {
                    $here = 0.0;
                    foreach (((array) ($doc['_words'] ?? []))[$field['field']] ?? [] as $stored) {
                        $here = max($here, self::factor($search, $word, (string) $stored));
                    }
                    foreach (((array) ($doc['_second'] ?? []))[$field['field']] ?? [] as $stored) {
                        $here = max($here, self::factor($search, $word, (string) $stored) / 2);
                    }
                    if ($here > 0) {
                        $matched[$field['field']] = true;
                    }
                    $best = max($best, $here * $field['weight'] * $word['factor']);
                }
                if ($best === 0.0) {
                    continue 2;
                }
                $score += $best;
            }
            $matchedIn = array_values(array_filter(array_column($search['fields'], 'field'), static fn (string $f): bool => isset($matched[$f])));
            $out[] = ['doc' => $doc, 'score' => $score, 'matchedIn' => $matchedIn, 'distance' => null];
        }

        return $out;
    }

    /**
     * What a stored word earns for a query word: 1 for the word or a synonym, 1/2 for its start, 1/4 for a typo.
     *
     * @param array<string, mixed> $search
     * @param QueryWord $word
     */
    private static function factor(array $search, array $word, string $stored): float
    {
        if ($stored === $word['word'] || in_array($stored, $word['synonyms'], true)) {
            return 1.0;
        }
        $memo = $search['memo'] . $word['word'] . "\0" . $stored;
        if (isset(self::$factors[$memo])) {
            return self::$factors[$memo];
        }
        if (count(self::$factors) >= self::FACTOR_LIMIT) {
            self::$factors = [];
        }

        return self::$factors[$memo] = self::matchFactor($search, $word['word'], $stored);
    }

    /** @param array<string, mixed> $search */
    private static function matchFactor(array $search, string $word, string $stored): float
    {
        $length = Text::length($word);
        if ($search['prefix'] !== null && $length >= $search['prefix'] && str_starts_with($stored, $word)) {
            return 0.5;
        }
        if ($search['typos'] === null || $length < $search['typos'][0]) {
            return 0.0;
        }

        return Text::within($word, $stored, $length >= $search['typos'][1] ? 2 : 1) ? 0.25 : 0.0;
    }
}
