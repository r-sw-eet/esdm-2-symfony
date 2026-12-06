<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use App\Shared\Query\PageSource;
use App\Shared\Query\QueryEngine;
use App\Shared\Query\QueryString;
use App\Shared\Query\RowSource;
use App\Shared\Query\Text;
use PHPUnit\Framework\TestCase;

/**
 * A list a store can answer whole (exact store forms, no words, distance or facets) is filtered,
 * ordered, paged and counted there, and answers exactly what the engine answers over every row.
 */
final class StorePageTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        $names = ['Zimmer', 'Öhler', 'Oehler', 'Ohm', 'ohm', '12-Achs', '5-Achs', 'Straße Bau', 'Strasse Bau', 'Äpfel AG', 'Apfel AG', 'Zimmer', 'Müller 10', 'Müller 9', 'Mueller 9', 'Ähre', 'éclair', 'Eclair', '', 'Zimmer'];
        $rows = [];
        foreach ($names as $i => $name) {
            $rows[] = [
                'id' => sprintf('c%02d', (37 * $i) % 41),
                'slug' => 's' . $i,
                'name' => $name,
                'district' => ['ML', 'HTQ', 'OQ', 'SJ'][$i % 4],
                'branch_codes' => [['28.41'], ['25.62'], ['25.62', '28.41'], ['24.51'], []][$i % 5],
                'listed_on' => '2026-01-' . sprintf('%02d', 1 + $i % 6),
            ];
        }

        return $rows;
    }

    private static function query(): string
    {
        return Fixtures::load(Fixtures::files('directory', 'pg')['src/Listing/Query/FindCompaniesQuery.php'], 'StorePageTest\\Directory', 'FindCompaniesQuery');
    }

    /** @return iterable<string, array{string}> */
    public static function lists(): iterable
    {
        $filters = ['', 'districts=ML', 'districts=ML&districts=OQ', 'branch=25.62', 'branches=28.41&branches=24.51', 'districts=OQ&branch=25.62', 'districts=', 'branch=nope'];
        foreach (['', 'sort=name', 'sort=-listedOn'] as $sort) {
            foreach ($filters as $filter) {
                foreach (['', 'pageSize=5', 'page=2&pageSize=5', 'page=3&pageSize=7', 'page=9&pageSize=15', 'page=99999999999999999&pageSize=50'] as $page) {
                    $qs = implode('&', array_filter([$sort, $filter, $page], static fn (string $p): bool => $p !== ''));
                    yield $qs === '' ? '(none)' : $qs => [$qs];
                }
            }
        }
    }

    /**
     * Catches a store order that differs from the engine's: German order (Ö as Oe, ß as ss, 9 before 10),
     * ties on the sort copy broken by the bytes and then the key, filters, paging and counts.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lists')]
    public function testTheStoreAnswersAListAsTheEngineDoes(string $qs): void
    {
        $q = self::query();
        $store = new MemoryPageStore(self::rows());
        $engine = QueryEngine::run($q::SPEC, $q::constraints(), self::rows(), QueryString::parse($qs));
        $paged = QueryEngine::run($q::SPEC, $q::constraints(), $store, QueryString::parse($qs));

        self::assertSame($engine, $paged);
        self::assertSame(['page'], $store->asked, 'the store answers the list itself');
    }

    /** Catches a store path that drops a constraint whose store form admits more rows than its rule. */
    public function testAStoreFormThatOnlyNarrowsKeepsTheEngine(): void
    {
        $q = self::query();
        $constraints = array_map(static function (array $c): array {
            $c['filter']['exact'] = false;

            return $c;
        }, $q::constraints());
        $store = new MemoryPageStore(self::rows());
        $answer = QueryEngine::run($q::SPEC, $constraints, $store, QueryString::parse('districts=ML&sort=name'));

        self::assertSame(['matching'], $store->asked);
        self::assertSame(QueryEngine::run($q::SPEC, $q::constraints(), self::rows(), QueryString::parse('districts=ML&sort=name')), $answer);
    }

    /** Catches a store path taken with words to match, a distance, facets or a sort the store cannot follow. */
    public function testWordsDistanceFacetsAndRelevanceKeepTheEngine(): void
    {
        $q = self::query();
        $order = new \ReflectionMethod(QueryEngine::class, 'storeOrder');
        $spec = $q::SPEC;
        $p = ['sort' => 'name', 'page' => 1, 'pageSize' => 15];

        self::assertNotNull($order->invoke(null, $spec, [], [], null, $p));
        self::assertNull($order->invoke(null, $spec, [], [], ['zimmer'], $p), 'words');
        self::assertNull($order->invoke(null, $spec, [], [], null, $p + ['near' => [51.0, -13.0]]), 'distance');
        self::assertNull($order->invoke(null, ['facets' => ['district' => 'district']] + $spec, [], [], null, $p), 'facets');
        self::assertNull($order->invoke(null, $spec, [], [], null, ['sort' => 'relevance'] + $p), 'a sort without a store order');
        $search = Fixtures::load(Fixtures::files('search', 'pg')['src/Listing/Query/FindCompaniesQuery.php'], 'StorePageTest\\Search', 'FindCompaniesQuery');
        self::assertArrayNotHasKey('relevance,name', $search::SPEC['storeSorts']);
        self::assertArrayHasKey('name', $search::SPEC['storeSorts']);
    }

    /** Catches a sort copy that is not stored next to its row, or not upgraded into rows stored without one. */
    public function testEveryListedTextSortIsStoredAndIndexed(): void
    {
        foreach (['pg' => "'_sort_name' => Text::sortCopy(", 'esdb' => "'_sort_name' => Text::sortCopy("] as $target => $column) {
            $projector = Fixtures::files('directory', $target)['src/Listing/ReadModel/CompaniesProjector.php'];
            self::assertStringContainsString($column, $projector, $target);
            self::assertStringContainsString('sortCopiesUpgrade()', $projector, $target);
            self::assertStringContainsString(' implements RowSource, PageSource', Fixtures::files('directory', $target)['src/Listing/ReadModel/CompaniesFinder.php'], $target);
        }
        self::assertStringContainsString("[['_sort_name' => 1, 'name' => 1, 'id' => 1]]", Fixtures::files('directory', 'esdb')['src/Listing/ReadModel/CompaniesProjector.php']);
        self::assertSame('oehler', Text::sortCopy('Öhler'));
    }
}

/** A store that answers like the PostgreSQL and MongoDB finders: exact filters, byte order, then paging. */
final class MemoryPageStore implements RowSource, PageSource
{
    /** @var list<string> */
    public array $asked = [];

    /** @param list<array<string, mixed>> $rows */
    public function __construct(private readonly array $rows)
    {
    }

    public function all(): array
    {
        $this->asked[] = 'all';

        return $this->rows;
    }

    public function whereEquals(string $column, string $value): array
    {
        $this->asked[] = 'whereEquals';

        return array_values(array_filter($this->rows, static fn (array $r): bool => (string) $r[$column] === $value));
    }

    public function matching(array $filters): array
    {
        $this->asked[] = 'matching';

        return $this->filtered($filters);
    }

    public function page(array $filters, array $order, int $limit, int $offset): array
    {
        $this->asked[] = 'page';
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

        return ['items' => $offset >= count($rows) ? [] : array_slice($rows, $offset, $limit), 'total' => count($rows)];
    }

    /**
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @return list<array<string, mixed>>
     */
    private function filtered(array $filters): array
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
