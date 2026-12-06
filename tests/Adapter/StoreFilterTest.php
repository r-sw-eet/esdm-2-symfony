<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Query\QueryEngine;
use App\Shared\Query\QueryString;
use App\Shared\Query\StoreFilter;
use Esdm\Generator\Adapter\Common\QuerySpec;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/** Proposal 0008 §6: the store applies the constraints it can serve by an index, so a filter reads only its rows. */
final class StoreFilterTest extends TestCase
{
    private static function query(string $example, string $path, string $class): string
    {
        return Fixtures::load(Fixtures::files($example, 'pg')[$path], 'StoreFilterTest\\' . ucfirst(str_replace('-', '', $example)), $class);
    }

    /** @return list<array<string, mixed>> */
    private static function companies(int $n): array
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['id' => sprintf('c%05d', $i), 'slug' => 's' . $i, 'name' => 'Firma ' . $i, 'district' => ['ML', 'HTQ', 'OQ', 'SJ'][$i % 4],
                'branch_codes' => [['25.62'], ['27.11', '25.62'], ['64.19']][$i % 3], 'listed_on' => '2026-01-01'];
        }
        $rows[] = ['id' => 'p1', 'slug' => 'p1', 'name' => 'Probe Eins', 'district' => 'XX', 'branch_codes' => ['99.99'], 'listed_on' => '2026-02-01'];
        $rows[] = ['id' => 'p2', 'slug' => 'p2', 'name' => 'Probe Zwei', 'district' => 'XX', 'branch_codes' => ['25.62', '99.99'], 'listed_on' => '2026-02-02'];

        return $rows;
    }

    /** Catches a list query that hands every row to the engine and filters in PHP: the store read the whole table. */
    public function testAFilteredListReadsOnlyItsRows(): void
    {
        $q = self::query('directory', 'src/Listing/Query/FindCompaniesQuery.php', 'FindCompaniesQuery');
        $rows = self::companies(5000);
        foreach (['districts=XX' => 2, 'branch=99.99' => 2, 'branches=99.99&branches=00.00' => 2, 'districts=XX&branch=25.62' => 1, 'districts=' => 0] as $qs => $want) {
            $source = new SearchCandidateSource($rows, null);
            $answer = QueryEngine::run($q::SPEC, $q::constraints(), $source, QueryString::parse($qs));

            self::assertSame(QueryEngine::run($q::SPEC, $q::constraints(), $rows, QueryString::parse($qs)), $answer, $qs);
            self::assertSame($want, $answer['total'], $qs);
            self::assertLessThanOrEqual($want, $source->handed, $qs . ' fetched ' . $source->handed . ' rows');
        }
    }

    /** Catches a store filter on a facet field: the facet would lose the counts of the values the filter drops. */
    public function testAFacetFieldStaysWithTheEngine(): void
    {
        $q = self::query('library', 'src/Circulation/Query/SearchCatalogQuery.php', 'SearchCatalogQuery');
        $copy = static fn (int $i): array => ['id' => sprintf('c%04d', $i), 'title_id' => 't', 'title' => 'Band ' . $i, 'authors' => 'A', 'subjects' => ['S'],
            'genre' => ['Roman', 'Krimi', 'Lyrik'][$i % 3], 'branch' => ['Hiltrup', 'Kinderhaus'][$i % 2], 'lat' => 51.9, 'lng' => 7.6, 'shelf_mark' => 'X',
            'status' => $i % 5 === 0 ? 'on-loan' : 'available'];
        $rows = array_map($copy, range(1, 300));
        foreach (['genres=Roman', 'genres=Roman&status=on-loan', 'branches=Hiltrup&genres=Krimi', 'status=on-loan'] as $qs) {
            $source = new SearchCandidateSource($rows, $q::SPEC['search']);
            $answer = QueryEngine::run($q::SPEC, $q::constraints(), $source, QueryString::parse($qs));
            self::assertSame(QueryEngine::run($q::SPEC, $q::constraints(), $rows, QueryString::parse($qs)), $answer, $qs);
        }
        $source = new SearchCandidateSource($rows, $q::SPEC['search']);
        QueryEngine::run($q::SPEC, $q::constraints(), $source, QueryString::parse('status=on-loan'));
        self::assertSame(60, $source->handed, 'the status filter, on no facet, goes to the store');
    }

    /** Catches a store form that drops rows the FEEL rule keeps, or a column a request could inject. */
    public function testTheStoreFormsReadAsTheRules(): void
    {
        $columns = ['id', 'district', 'branch_codes', 'year', 'open'];
        self::assertSame(['TRUE', []], StoreFilter::sql([], $columns));
        self::assertSame(
            ['district = ? AND district IN (?, ?) AND branch_codes @> ?::jsonb AND (branch_codes @> ?::jsonb OR branch_codes @> ?::jsonb) AND year = ? AND open = ?',
                ['ML', 'ML', 'OQ', '["25.62"]', '["a"]', '["ü"]', '2026', 'true']],
            StoreFilter::sql([
                ['op' => 'eq', 'column' => 'district', 'value' => 'ML'],
                ['op' => 'in', 'column' => 'district', 'value' => ['ML', 'OQ']],
                ['op' => 'has', 'column' => 'branch_codes', 'value' => '25.62'],
                ['op' => 'hasAny', 'column' => 'branch_codes', 'value' => ['a', 'ü']],
                ['op' => 'eq', 'column' => 'year', 'value' => 2026],
                ['op' => 'eq', 'column' => 'open', 'value' => true],
            ], $columns),
        );
        // PostgreSQL text holds no NUL: such a value matches nothing instead of failing the statement
        self::assertSame(['FALSE AND district IN (?) AND FALSE', ['ML']], StoreFilter::sql([
            ['op' => 'has', 'column' => 'branch_codes', 'value' => "\0"],
            ['op' => 'in', 'column' => 'district', 'value' => ["a\0", 'ML']],
            ['op' => 'hasAny', 'column' => 'branch_codes', 'value' => ["\0"]],
        ], $columns));
        self::assertSame(['FALSE AND FALSE', []], StoreFilter::sql([['op' => 'in', 'column' => 'district', 'value' => []], ['op' => 'hasAny', 'column' => 'branch_codes', 'value' => []]], $columns));
        self::assertSame(
            [['district' => 'ML'], ['district' => ['$in' => ['ML', 'OQ']]], ['branch_codes' => '25.62'], ['branch_codes' => ['$in' => ['a']]]],
            StoreFilter::mongo([
                ['op' => 'eq', 'column' => 'district', 'value' => 'ML'],
                ['op' => 'in', 'column' => 'district', 'value' => ['ML', 'OQ']],
                ['op' => 'has', 'column' => 'branch_codes', 'value' => '25.62'],
                ['op' => 'hasAny', 'column' => 'branch_codes', 'value' => ['a']],
            ], $columns),
        );
        $this->expectException(\InvalidArgumentException::class);
        StoreFilter::sql([['op' => 'eq', 'column' => 'id; DROP TABLE x', 'value' => 1]], $columns);
    }

    /** Catches a store form for a rule the store cannot serve exactly: a comparison, an `or`, a list on both sides. */
    public function testOnlyIndexServedRulesGetAStoreForm(): void
    {
        $files = Fixtures::files('directory', 'pg');
        self::assertMatchesRegularExpression("/'filter' => \\[\\s+'op' => 'hasAny',\\s+'column' => 'branch_codes',\\s+'param' => 'branches',\\s+'exact' => true,\\s+\\]/", $files['src/Listing/Query/FindCompaniesQuery.php']);
        $model = Fixtures::model('directory');
        $readModel = array_values($model->boundedContexts)[0]->readModel('companies');
        $params = ['districts' => ['type' => 'array', 'items' => 'string'], 'name' => ['type' => 'string'], 'branch' => ['type' => 'string']];
        foreach (['row.name < name', 'row.district = name or row.district = branch', 'not(row.district = name)', 'row.branchCodes = branch', 'list contains(districts, row.branchCodes)'] as $rule) {
            self::assertNull(QuerySpec::filter(\Esdm\Generator\Feel\Feel::parse($rule), $readModel, $params), $rule);
        }
        self::assertSame(['op' => 'eq', 'column' => 'district', 'param' => 'name', 'exact' => true], QuerySpec::filter(\Esdm\Generator\Feel\Feel::parse('name = row.district'), $readModel, $params));
    }

    /** Catches a read model without the index its constraints filter on, on a new table and on one an older generator made. */
    public function testEveryFilteredFieldLeadsAnIndex(): void
    {
        $want = [
            'directory' => ['rm_companies' => ['slug' => '(slug)', 'district' => '(district)', 'branch_codes' => 'USING GIN (branch_codes) WITH (fastupdate = off)']],
            'library' => [
                'rm_catalog' => ['status' => '(status)'],
                'rm_fines' => ['reader_id' => '(reader_id)', 'status' => '(status)'],
                'rm_loans' => ['reader_id' => '(reader_id)', 'copy_id' => '(copy_id)', 'status' => '(status)'],
                'rm_readers' => ['status' => '(status)', 'card_number' => '(card_number)'],
                'rm_titles' => ['genre' => '(genre)', 'authors' => '(authors)', 'isbn' => '(isbn)'],
            ],
        ];
        foreach ($want as $example => $tables) {
            $esdb = Fixtures::files($example, 'esdb');
            foreach ($tables as $table => $columns) {
                $class = str_replace(' ', '', ucwords(str_replace('_', ' ', substr($table, 3)))) . 'Projector.php';
                $esdbProjector = implode("\n", array_filter($esdb, static fn (string $path): bool => str_ends_with($path, '/' . $class), ARRAY_FILTER_USE_KEY));
                foreach ($columns as $column => $form) {
                    self::assertStringContainsString("[['" . $column . "' => 1]]", $esdbProjector, $table . '.' . $column);
                }
            }
        }
        // a search index needs an index only for what it compares with `=`; its words narrow the rest
        self::assertStringNotContainsString("[['genre' => 1]]", Fixtures::files('library', 'esdb')['src/Circulation/ReadModel/CatalogProjector.php']);
    }
}
