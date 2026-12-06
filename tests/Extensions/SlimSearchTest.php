<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use App\Shared\Query\PageSource;
use App\Shared\Query\QueryEngine;
use App\Shared\Query\QueryString;
use App\Shared\Query\SearchSource;
use App\Shared\Query\SlimCandidate;
use App\Shared\Query\SlimSource;
use App\Shared\Query\Text;
use PHPUnit\Framework\TestCase;

/**
 * A search over a store that hands out slim candidates (the columns the engine reads, the stored
 * words cut to those a query word can match, store facets and a store distance ranking) answers
 * byte for byte what the engine answers over whole rows, and reads only the page's rows whole.
 */
final class SlimSearchTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        $names = [
            'Müller Metallbau GmbH', 'Mueller Metallbau GmbH', 'Muller Maschinen KG', 'Straße und Bau AG', 'Strasse Bau OHG',
            'Öhler Präzision', 'Oehler Praezision', 'Bäckerei Müller', 'Zimmerei Zimmer', 'Zimmerei Zimmer',
            'Metallbau 9', 'Metallbau 10', 'Drehteile Fräsen GmbH', 'Werkzeugmaschinen Ost', 'Zerspanung Süd',
            'Éclair Café', 'Eclair Cafe', 'Maschinenbau Größe', 'Grosse Maschinenbau', 'Bau',
        ];
        $cities = ['Lüdenbracht', 'Luedenbracht', 'Habel', 'Isenrath', 'Plettenhorn'];
        $titles = [['Herstellung von Metallkonstruktionen'], ['Mechanik a. n. g.', 'Herstellung von Werkzeugmaschinen'], ['Bäckerei'], [], ['Fräsen und Drehen', 'Zerspanung']];
        $descriptions = ['Stahl und Blech aus Südwestheide', '', 'Brot und Brötchen', 'Präzisionsteile, Fräsen, Drehen', 'Bauen mit Holz und Stein'];
        $rows = [];
        foreach ($names as $i => $name) {
            $rows[] = [
                'id' => sprintf('c%02d', (37 * $i) % 41),
                'slug' => 's' . $i,
                'name' => $name,
                'city' => $cities[$i % 5],
                'district' => ['ML', 'HTQ', 'OQ', 'SJ'][$i % 4],
                'branch_codes' => [['28.41'], ['25.62'], ['25.62', '28.41'], ['24.51'], []][$i % 5],
                'branch_titles' => $titles[$i % 5],
                'description' => $descriptions[$i % 5],
                // pairs of rows share a spot, so distances tie and the key decides
                'lat' => 51.2 + intdiv($i, 2) * 0.013,
                'lng' => 7.6 + intdiv($i, 2) * 0.011,
                'listed_on' => '2026-01-' . sprintf('%02d', 1 + $i % 6),
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private static function tunedRows(): array
    {
        return array_map(static fn (array $r): array => array_intersect_key($r, array_flip(['id', 'name', 'city', 'branch_titles', 'description'])), self::rows());
    }

    private static function query(string $class): string
    {
        return Fixtures::load(Fixtures::files('search', 'pg')['src/Listing/Query/' . $class . '.php'], 'SlimSearchTest\\Search', $class);
    }

    /** @return iterable<string, array{string, string}> */
    public static function searches(): iterable
    {
        $words = ['', 'q=müller', 'q=mueller', 'q=muller', 'q=mül', 'q=mueler', 'q=metallbau', 'q=strasse', 'q=straße', 'q=bau+gmbh',
            'q=fräsen', 'q=fraesen', 'q=praezision', 'q=zimmer', 'q=xylophon', 'q=%21%21', 'q=metalbau+habel', 'q=éclair', 'q=10'];
        $filters = ['', 'districts=ML', 'districts=ML&districts=OQ', 'branch=25.62', 'districts=OQ&branch=28.41', 'branch=nope'];
        $orders = ['', 'sort=name', 'sort=-listedOn', 'sort=distance&near=51.25,-12.35', 'near=51.21,-12.39', 'sort=name&near=51.3,-12.3'];
        $pages = ['', 'pageSize=3', 'page=2&pageSize=3', 'page=99&pageSize=50'];
        foreach ($words as $w) {
            foreach ($filters as $f) {
                foreach ($orders as $o) {
                    foreach ($pages as $pg) {
                        $qs = implode('&', array_filter([$w, $f, $o, $pg], static fn (string $s): bool => $s !== ''));
                        yield 'find-companies?' . $qs => ['FindCompaniesQuery', $qs];
                    }
                }
            }
        }
        foreach (['q=zerspanung', 'q=werkzeugmaschine', 'q=verfräsen', 'q=bäckereien', 'q=drehen', 'q=maschin', 'q=mechanik+zimmer', ''] as $w) {
            foreach (['', 'page=2&pageSize=2'] as $pg) {
                $qs = implode('&', array_filter([$w, $pg], static fn (string $s): bool => $s !== ''));
                yield 'find-companies-tuned?' . $qs => ['FindCompaniesTunedQuery', $qs];
            }
        }
    }

    /**
     * Catches a slim candidate that scores, filters, counts or orders differently from a whole row:
     * second spellings, prefixes, typos, folded letters, stemming and synonyms, facets, distance ties.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('searches')]
    public function testSlimCandidatesAnswerWhatWholeRowsAnswer(string $class, string $qs): void
    {
        $q = self::query($class);
        $rows = $class === 'FindCompaniesQuery' ? self::rows() : self::tunedRows();
        $whole = QueryEngine::run($q::SPEC, $q::constraints(), new WholeSearchStore($rows, $q::SPEC['search']), QueryString::parse($qs));
        $slim = QueryEngine::run($q::SPEC, $q::constraints(), new SlimSearchStore($rows, $q::SPEC['search']), QueryString::parse($qs));

        self::assertSame(json_encode($whole, JSON_THROW_ON_ERROR), json_encode($slim, JSON_THROW_ON_ERROR));
    }

    /** Catches a search that measures the same typo distance again on every request: factors are kept, bounded. */
    public function testAWorkerKeepsWordFactorsAndBoundsThem(): void
    {
        $kept = new \ReflectionProperty(QueryEngine::class, 'factors');
        $kept->setValue(null, []);
        $q = self::query('FindCompaniesQuery');
        $ask = static fn (): array => QueryEngine::run($q::SPEC, $q::constraints(), new WholeSearchStore(self::rows(), $q::SPEC['search']), QueryString::parse('q=mueler'));
        $first = $ask();
        self::assertNotSame([], $kept->getValue(), 'the typo factors of the request are kept');
        self::assertSame($first, $ask(), 'the kept factors answer the same');

        // FACTOR_LIMIT 200 000 entries (blueprint memos): a full memo is cleared as a whole
        $kept->setValue(null, array_fill_keys(array_map('strval', range(1, QueryEngine::FACTOR_LIMIT)), 0.0));
        self::assertSame($first, $ask());
        self::assertLessThan(QueryEngine::FACTOR_LIMIT, count($kept->getValue()));
        self::assertSame(200_000, QueryEngine::FACTOR_LIMIT);
    }

    /**
     * Catches an engine that tells a slim candidate by a key in the row: a whole row that has that key,
     * as a field of its own or as the store's word column read along, is then scored from the wrong data.
     */
    public function testAWholeRowIsScoredFromItsOwnColumnsWhateverItsKeys(): void
    {
        $q = self::query('FindCompaniesQuery');
        $rows = self::rows();
        foreach (['{"name":[["nothing"],[]]}', ['name' => [['nothing'], []]], 'x'] as $fields) {
            $marked = array_map(static fn (array $row): array => $row + ['_fields' => $fields], $rows);
            foreach (['q=metallbau', 'q=mueller+habel', 'q=fräsen&sort=name'] as $qs) {
                $plain = QueryEngine::run($q::SPEC, $q::constraints(), new WholeSearchStore($rows, $q::SPEC['search']), QueryString::parse($qs));
                $own = QueryEngine::run($q::SPEC, $q::constraints(), new WholeSearchStore($marked, $q::SPEC['search']), QueryString::parse($qs));
                self::assertGreaterThan(0, $plain['total'], $qs);
                self::assertSame($plain['total'], $own['total'], $qs);
                self::assertSame($plain['hits'], $own['hits'], $qs);
                self::assertSame(array_column($plain['items'], 'id'), array_column($own['items'], 'id'), $qs);
                // rows handed over as a plain list are whole rows too
                self::assertSame($plain['total'], QueryEngine::run($q::SPEC, $q::constraints(), $marked, QueryString::parse($qs))['total'], $qs);
            }
        }
    }

    /**
     * Catches a facet that counts what is no string: the engine spelled true as "1" and null as "",
     * the PostgreSQL store "true" and "1.0", so one row gave different counts by the path it took.
     */
    public function testAFacetCountsStringsAlone(): void
    {
        $q = self::query('FindCompaniesQuery');
        $rows = self::rows();
        $rows[0]['branch_codes'] = ['25.62', true, 1.0, null, 7, '25.62'];
        $rows[1]['branch_codes'] = [false, null];
        $rows[10]['district'] = null;
        $plain = QueryEngine::run($q::SPEC, $q::constraints(), $rows, QueryString::parse('q=metallbau'));
        self::assertSame(
            '{"district":[{"value":"HTQ","count":1},{"value":"ML","count":1},{"value":"SJ","count":1}],"branchCodes":[{"value":"25.62","count":2},{"value":"28.41","count":1}]}',
            json_encode($plain['facets']),
        );
        // the store paths count the same: whole rows, slim candidates, and without words the store's own count
        foreach (['q=metallbau', '', 'districts=OQ'] as $qs) {
            $engine = QueryEngine::run($q::SPEC, $q::constraints(), $rows, QueryString::parse($qs));
            foreach ([new WholeSearchStore($rows, $q::SPEC['search']), new SlimSearchStore($rows, $q::SPEC['search'])] as $store) {
                self::assertSame(json_encode($engine['facets']), json_encode(QueryEngine::run($q::SPEC, $q::constraints(), $store, QueryString::parse($qs))['facets']), $qs);
            }
        }

        $mongo = Fixtures::files('search', 'esdb')['src/Listing/ReadModel/CompaniesFinder.php'];
        self::assertStringContainsString("['\$filter' => ['input' => \$field, 'cond' => ['\$eq' => [['\$type' => '\$\$this'], 'string']]]]", $mongo);
        self::assertStringContainsString("['\$cond' => [['\$eq' => [['\$type' => \$field], 'string']], [\$field], []]]", $mongo);
    }

    /** Catches an engine that still reads every candidate whole instead of the page's rows alone. */
    #[\PHPUnit\Framework\Attributes\DataProvider('searches')]
    public function testOnlyThePageIsReadWhole(string $class, string $qs): void
    {
        $q = self::query($class);
        $store = new SlimSearchStore($class === 'FindCompaniesQuery' ? self::rows() : self::tunedRows(), $q::SPEC['search']);
        $p = QueryString::parse($qs);
        QueryEngine::run($q::SPEC, $q::constraints(), $store, $p);

        self::assertLessThanOrEqual((int) ($p['pageSize'][0] ?? 15), $store->wholeRows, $qs);
    }

    /**
     * Catches a page that shows a row the query no longer finds: between the scoring of the slim
     * candidates and the read of the page's rows, a projection deleted or rewrote one of them.
     */
    public function testARowThatChangedAfterTheScoringIsLeftOffThePage(): void
    {
        $q = self::query('FindCompaniesQuery');
        foreach (['q=metallbau&districts=ML&districts=HTQ&districts=SJ&districts=OQ' => 'with words', 'districts=ML&districts=HTQ&sort=name&near=51.3,-12.3' => 'filters alone, by name', 'districts=ML&districts=HTQ&sort=distance&near=51.25,-12.35' => 'nearest first'] as $qs => $path) {
            $before = QueryEngine::run($q::SPEC, $q::constraints(), new SlimSearchStore(self::rows(), $q::SPEC['search']), QueryString::parse($qs));
            $ids = array_column($before['items'], 'id');
            self::assertGreaterThanOrEqual(4, count($ids), $path);
            $byId = array_column(self::rows(), null, 'id');

            $store = new SlimSearchStore(self::rows(), $q::SPEC['search']);
            // one row is deleted, one moves out of the filter, one is renamed, one changes a field the query does not ask about
            $store->since = [
                $ids[0] => null,
                $ids[1] => ['district' => 'UN'] + $byId[$ids[1]],
                $ids[2] => ['name' => 'Umbenannt', 'description' => '', 'branch_titles' => [], 'city' => 'Habel'] + $byId[$ids[2]],
                $ids[3] => ['slug' => 'neu'] + $byId[$ids[3]],
            ];
            $after = QueryEngine::run($q::SPEC, $q::constraints(), $store, QueryString::parse($qs));

            $gone = str_starts_with($qs, 'q=') ? [$ids[0], $ids[1], $ids[2]] : [$ids[0], $ids[1]];
            self::assertSame(array_values(array_diff($ids, $gone)), array_column($after['items'], 'id'), $path . ': the rows left, in their order');
            self::assertSame('neu', array_column($after['items'], 'slug', 'id')[$ids[3]], $path . ': a row that still matches is shown as it is now');
            self::assertSame($before['total'], $after['total'], $path . ': the total stays as scored');
            self::assertSame(json_encode($before['facets'] ?? null), json_encode($after['facets'] ?? null), $path . ': and so do the facets');
        }
    }

    /** Catches a store ranking whose margin lets a row that ties on the rounded distance fall off the page; a store stays within half a meter. */
    public function testTheNearestRankingKeepsRowsThatTie(): void
    {
        $q = self::query('FindCompaniesQuery');
        foreach (['0.0', '0.4', '-0.4', '0.45'] as $skew) {
            foreach (['pageSize=1', 'pageSize=2', 'page=2&pageSize=2', 'page=3&pageSize=3'] as $page) {
                $qs = 'sort=distance&near=51.239,-12.367&' . $page;
                $whole = QueryEngine::run($q::SPEC, $q::constraints(), new WholeSearchStore(self::rows(), $q::SPEC['search']), QueryString::parse($qs));
                $slim = QueryEngine::run($q::SPEC, $q::constraints(), new SlimSearchStore(self::rows(), $q::SPEC['search'], (float) $skew), QueryString::parse($qs));
                self::assertSame(json_encode($whole), json_encode($slim), $skew . ' ' . $qs);
            }
        }
    }
}

/** A search store that hands out whole rows, as before slim candidates. */
class WholeSearchStore implements SearchSource
{
    public int $wholeRows = 0;

    /** @var array<string, array{words: list<string>, branch: list<string>, fields: array<string, array{0: list<string>, 1: list<string>}>}> */
    protected array $words = [];

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $search
     */
    public function __construct(protected readonly array $rows, array $search)
    {
        foreach ($rows as $row) {
            $this->words[(string) $row['id']] = QueryEngine::rowWords($search, $row);
        }
    }

    public function all(): array
    {
        return $this->whole($this->rows);
    }

    public function whereEquals(string $column, string $value): array
    {
        return $this->whole(array_values(array_filter($this->rows, static fn (array $r): bool => (string) $r[$column] === $value)));
    }

    public function matching(array $filters): array
    {
        return $this->whole($this->filtered($filters));
    }

    public function vocabulary(bool $branch): array
    {
        $out = [];
        foreach ($this->words as $words) {
            foreach ($words[$branch ? 'branch' : 'words'] as $word) {
                $out[$word] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    public function withWords(array $any, array $filters = []): array
    {
        return $this->whole($this->holding($any, $filters));
    }

    /**
     * @param list<list<string>> $any
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @return list<array<string, mixed>>
     */
    protected function holding(array $any, array $filters): array
    {
        return array_values(array_filter($this->filtered($filters), function (array $row) use ($any): bool {
            foreach ($any as $words) {
                if (array_intersect($this->words[(string) $row['id']]['words'], $words) === []) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    protected function whole(array $rows): array
    {
        $this->wholeRows += count($rows);

        return $rows;
    }

    /**
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @return list<array<string, mixed>>
     */
    protected function filtered(array $filters): array
    {
        return array_values(array_filter($this->rows, static function (array $row) use ($filters): bool {
            foreach ($filters as $f) {
                $v = $row[$f['column']];
                $ok = match ($f['op']) {
                    'eq' => $v === $f['value'],
                    'in' => in_array($v, (array) $f['value'], true),
                    'has' => in_array($f['value'], (array) $v, true),
                    'hasAny' => array_intersect((array) $v, (array) $f['value']) !== [],
                };
                if (!$ok) {
                    return false;
                }
            }

            return true;
        }));
    }
}

/** A store that answers like the PostgreSQL and MongoDB finders' slim reads; its distance may be off by a skew. */
final class SlimSearchStore extends WholeSearchStore implements SlimSource, PageSource
{
    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $search
     */
    public function __construct(array $rows, array $search, private readonly float $skew = 0.3)
    {
        parent::__construct($rows, $search);
    }

    public function slim(array $columns, array $filters, ?array $any, array $wanted): array
    {
        $keep = array_fill_keys($wanted, true);
        $kept = static fn (array $words): array => array_values(array_filter($words, static fn (string $w): bool => isset($keep[$w])));
        $out = [];
        foreach ($any === null ? $this->filtered($filters) : $this->holding($any, $filters) as $row) {
            $words = [];
            if ($any !== null) {
                foreach ($this->words[(string) $row['id']]['fields'] as $column => [$first, $second]) {
                    $words[$column] = [$kept($first), $kept($second)];
                }
            }
            $out[] = new SlimCandidate(array_intersect_key($row, array_flip($columns)), $words);
        }

        return $out;
    }

    /** @var array<string, array<string, mixed>|null> rows written between the scoring and the read of the page: the new row, or null for a deleted one */
    public array $since = [];

    public function byKeys(array $keys): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            if (array_key_exists((string) $row['id'], $this->since)) {
                $row = $this->since[(string) $row['id']];
            }
            if ($row !== null && in_array((string) $row['id'], $keys, true)) {
                $out[(string) $row['id']] = $row;
            }
        }
        $this->wholeRows += count($out);

        return $out;
    }

    public function facetCounts(array $facets): array
    {
        $out = [];
        foreach ($facets as $column => $filters) {
            $out[$column] = [];
            foreach ($this->filtered($filters) as $row) {
                $value = $row[$column] ?? null;
                // a store counts strings alone, as the finders' SQL and pipeline do
                foreach (array_unique(array_filter(is_array($value) ? $value : [$value], 'is_string')) as $v) {
                    $out[$column][$v] = ($out[$column][$v] ?? 0) + 1;
                }
            }
        }

        return $out;
    }

    public function nearest(array $columns, array $filters, array $geo, float $lat, float $lng, int $reach): array
    {
        $rows = $this->filtered($filters);
        // a store's own distance, a little off the engine's in a way that differs per row
        $distance = function (array $row) use ($geo, $lat, $lng): float {
            $phi1 = deg2rad($lat);
            $phi2 = deg2rad((float) $row[$geo['lat']]);
            $a = sin(($phi2 - $phi1) / 2) ** 2 + cos($phi1) * cos($phi2) * sin(deg2rad((float) $row[$geo['lng']] - $lng) / 2) ** 2;

            return 2 * 6371000.0 * asin(sqrt(min(1.0, $a))) + $this->skew * (crc32((string) $row['id']) % 2 === 0 ? 1 : -1);
        };
        $ds = array_map($distance, $rows);
        $sorted = $ds;
        sort($sorted);
        $edge = ($sorted[min(max(0, $reach - 1), count($sorted) - 1)] ?? INF) + 2;
        $out = [];
        foreach ($rows as $i => $row) {
            if ($ds[$i] <= $edge) {
                $out[] = array_intersect_key($row, array_flip($columns));
            }
        }

        return ['rows' => $out, 'total' => count($rows)];
    }

    public function page(array $filters, array $order, int $limit, int $offset): array
    {
        $rows = $this->filtered($filters);
        $value = static fn (array $row, string $column): mixed => str_starts_with($column, '_sort_') ? Text::sortCopy((string) $row[substr($column, 6)]) : $row[$column];
        usort($rows, static function (array $a, array $b) use ($order, $value): int {
            foreach ($order as $o) {
                $c = $o['text'] ? strcmp((string) $value($a, $o['column']), (string) $value($b, $o['column'])) : $value($a, $o['column']) <=> $value($b, $o['column']);
                if ($c !== 0) {
                    return $o['desc'] ? -$c : $c;
                }
            }

            return 0;
        });
        $items = $offset >= count($rows) ? [] : array_slice($rows, $offset, $limit);
        $this->wholeRows += count($items);

        return ['items' => $items, 'total' => count($rows)];
    }
}
