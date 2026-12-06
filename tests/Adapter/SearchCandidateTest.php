<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Query\QueryEngine;
use App\Shared\Query\QueryString;
use App\Shared\Query\SearchSource;
use App\Shared\Query\Text;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/** Proposal 0009 over a store: only the rows a query can match leave it, and the answers stay the same. */
final class SearchCandidateTest extends TestCase
{
    private static function query(string $example, string $path, string $class): string
    {
        return Fixtures::load(Fixtures::files($example, 'pg')[$path], 'SearchCandidateTest\\' . ucfirst(str_replace('-', '', $example)), $class);
    }

    /** @return array<string, mixed> */
    private static function answer(string $class, array|SearchSource $rows, string $qs): array
    {
        return QueryEngine::run($class::SPEC, $class::constraints(), $rows, QueryString::parse($qs));
    }

    /** @return list<array<string, mixed>> */
    private static function copies(int $filler): array
    {
        $copy = static fn (string $id, string $title, string $genre, string $branch): array => [
            'id' => $id, 'title_id' => 't-' . $id, 'title' => $title, 'authors' => 'Autor ' . substr($id, -3), 'subjects' => ['Bestand'],
            'genre' => $genre, 'branch' => $branch, 'lat' => 51.96, 'lng' => 7.62, 'shelf_mark' => 'X', 'status' => 'available',
        ];
        $rows = [];
        for ($i = 0; $i < $filler; $i++) {
            $rows[] = $copy(sprintf('c%05d', $i), 'Sammelband ' . $i, $i % 2 === 0 ? 'Roman' : 'Sachbuch', $i % 3 === 0 ? 'Hiltrup' : 'Zentralbibliothek');
        }
        $rows[] = $copy('m00001', 'Die Vermessung der Welt', 'Roman', 'Zentralbibliothek');
        $rows[] = $copy('m00002', 'Vermessung des Himmels', 'Sachbuch', 'Hiltrup');

        return $rows;
    }

    /** Catches a search that loads the whole read model and scores every row in PHP. */
    public function testASearchFetchesOnlyTheRowsThatCanMatch(): void
    {
        $q = self::query('library', 'src/Circulation/Query/SearchCatalogQuery.php', 'SearchCatalogQuery');
        $rows = self::copies(5000);
        foreach (['q=vermessung', 'q=Vermesung', 'q=verm', 'q=vermessung&genres=Roman', 'q=vermessung%20welt&sort=title,branch'] as $qs) {
            $source = new SearchCandidateSource($rows, $q::SPEC['search']);
            $answer = self::answer($q, $source, $qs);

            self::assertSame(self::answer($q, $rows, $qs), $answer, $qs);
            self::assertGreaterThan(0, $answer['total'], $qs);
            self::assertLessThanOrEqual(2, $source->handed, $qs . ' fetched ' . $source->handed . ' rows');
        }
    }

    /** Catches a one-row query that scans every row instead of looking its row up. */
    public function testAOneRowLookupFetchesOneRow(): void
    {
        $byIsbn = self::query('library', 'src/Cataloging/Query/GetTitleByIsbnQuery.php', 'GetTitleByIsbnQuery');
        $titles = array_map(static fn (int $i): array => ['id' => sprintf('t%05d', $i), 'isbn' => sprintf('978-%05d', $i), 'title' => 'T' . $i], range(1, 5000));
        $source = new SearchCandidateSource($titles, null);
        $answer = self::answer($byIsbn, $source, 'isbn=978-04711');

        self::assertSame(self::answer($byIsbn, $titles, 'isbn=978-04711'), $answer);
        self::assertSame(1, $answer['total']);
        self::assertSame(1, $source->handed);

        $byKey = Fixtures::load(Fixtures::files('todo', 'pg')['src/Tasks/Query/GetTaskQuery.php'], 'SearchCandidateTest\\Todo', 'GetTaskQuery');
        $tasks = array_map(static fn (int $i): array => ['id' => sprintf('t%05d', $i), 'title' => 'Task ' . $i], range(1, 5000));
        foreach (['id=t00042' => 1, 'id=nobody' => 0] as $qs => $fetched) {
            $source = new SearchCandidateSource($tasks, null);
            self::assertSame(self::answer($byKey, $tasks, $qs), self::answer($byKey, $source, $qs), $qs);
            self::assertSame($fetched, $source->handed, $qs);
        }
    }

    /** @return list<array<string, mixed>> */
    private static function companies(): array
    {
        $c = static fn (string $id, string $name, string $city, string $district, array $codes, array $titles, string $description, float $lat): array => [
            'id' => $id, 'slug' => $id, 'name' => $name, 'city' => $city, 'district' => $district, 'branch_codes' => $codes,
            'branch_titles' => $titles, 'description' => $description, 'lat' => $lat, 'lng' => 7.6, 'listed_on' => '2026-01-' . substr($id, -2),
        ];

        return [
            $c('co01', 'Öhler Fräsen GmbH', 'Lüdenbracht', 'ML', ['25.62'], ['Fräsen', 'Drehen'], 'Werkzeugmaschinen und Zerspanung', 51.2),
            $c('co02', 'Ohm Elektro', 'Arnwalde', 'HTQ', ['27.11'], ['Elektromotoren'], 'Motoren für Werkzeuge', 51.4),
            $c('co03', 'Kasse und Konto', 'Olda', 'OQ', ['64.19'], ['Banken'], 'Die Kasse am Markt', 51.0),
            $c('co04', 'Werkzeugbau Siegal', 'Siegal', 'SJ', ['25.73'], ['Werkzeuge', 'Formenbau'], 'Werkzeugen aus Stahl, gedreht', 50.9),
            $c('co05', 'Drehteile 2000', 'Isenrath', 'ML', ['25.62', '28.41'], ['Drehen', 'Fräsen'], 'Präzisionsdrehteile', 51.37),
            $c('co06', 'Stahl & Söhne', 'Mesbrink', 'HTQ', ['24.10'], ['Stahlerzeugung'], 'Stahl seit 1890', 51.35),
        ];
    }

    /** Catches a store filter that admits other rows than the scorer: prefix, typo, umlaut, synonym, stem, prefix cutting. */
    public function testTheStoreAnswersLikeTheFullScan(): void
    {
        $rows = self::companies();
        $tunedRows = array_map(static fn (array $r): array => array_intersect_key($r, array_flip(['id', 'name', 'city', 'branch_titles', 'description'])), $rows);
        $cases = [
            ['FindCompaniesQuery', $rows, ['', 'q=', 'q=%21%21', 'q=fraesen', 'q=frasen', 'q=Fräsen', 'q=wer', 'q=werkzeugmaschiene', 'q=ohler', 'q=oehler',
                'q=drehen&districts=ML', 'q=drehen&branch=28.41', 'q=stahl%20siegal', 'q=nichts', 'q=werk&sort=name&pageSize=2&page=2',
                'q=drehen&near=51.3,-12.4&sort=distance', 'districts=HTQ', 'q=kasse', 'q=2000']],
            ['FindCompaniesTunedQuery', $tunedRows, ['q=zerspanung', 'q=fraesen', 'q=werkzeugen', 'q=werkzeug', 'q=gedrehen', 'q=verdrehen', 'q=gefraesen',
                'q=werkzueg', 'q=kassen', 'q=motor', 'q=drehteile', 'q=dreh']],
        ];
        foreach ($cases as [$class, $data, $queries]) {
            $q = self::query('search', 'src/Listing/Query/' . $class . '.php', $class);
            foreach ($queries as $qs) {
                $source = new SearchCandidateSource($data, $q::SPEC['search']);
                self::assertSame(self::answer($q, $data, $qs), self::answer($q, $source, $qs), $class . ' ' . $qs);
            }
        }
    }

    /** Catches a bounded typo check that stops early and disagrees with the full distance. */
    public function testTheBoundedTypoCheckAgreesWithTheDistance(): void
    {
        mt_srand(7);
        $word = static function (bool $ascii): string {
            $letters = $ascii ? ['a', 'b', 'c', 'a', 'b', 'd'] : ['a', 'b', 'c', 'd', 'é', 'ø'];
            $w = '';
            for ($i = 0, $n = mt_rand(0, 7); $i < $n; $i++) {
                $w .= $letters[mt_rand(0, 5)];
            }

            return $w;
        };
        for ($k = 0; $k < 6000; $k++) {
            $ascii = $k % 2 === 0;
            [$a, $b, $max] = [$word($ascii), $word($ascii), mt_rand(0, 3)];
            self::assertSame(Text::osaDistance($a, $b) <= $max, Text::within($a, $b, $max), "$a / $b / $max");
        }
        self::assertTrue(Text::within('werkzueg', 'werkzeug', 1));
        self::assertFalse(Text::within('abcd', 'badc', 1));
    }

    /** Catches a generator that still hands the engine every row, or a store that keeps no words. */
    public function testTheGeneratedStoresKeepWordsAndLookUpByKey(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $files = Fixtures::files('library', $target);
            $controller = $files['src/Circulation/Api/CirculationController.php'];
            self::assertStringNotContainsString('->all()', $controller, $target);
            self::assertStringContainsString('implements SlimSource', $files['src/Circulation/ReadModel/CatalogFinder.php'], $target);
            self::assertStringContainsString('implements RowSource', $files['src/Cataloging/ReadModel/TitlesFinder.php'], $target);
            self::assertStringContainsString('QueryEngine::reindex', $files['src/Circulation/ReadModel/CatalogProjector.php'], $target);
        }
        self::assertStringContainsString("[['isbn' => 1]]", Fixtures::files('library', 'esdb')['src/Cataloging/ReadModel/TitlesProjector.php']);
        // the read store is MongoDB on both targets: one projector and one finder serve both
        foreach (['src/Circulation/ReadModel/CatalogProjector.php', 'src/Circulation/ReadModel/CatalogFinder.php', 'src/Cataloging/ReadModel/TitlesProjector.php'] as $path) {
            self::assertSame(Fixtures::files('library', 'esdb')[$path], Fixtures::files('library', 'pg')[$path], $path);
        }
    }

    /** Catches a boot that leaves a table of an older generator without words, indexes or counts. */
    public function testTheBootUpgradesTablesOfAnOlderGenerator(): void
    {
        $esdb = Fixtures::files('library', 'esdb');
        self::assertStringContainsString("'_words' => ['\$exists' => false]", $esdb['src/Circulation/ReadModel/CatalogProjector.php']);
        self::assertStringContainsString('$rows = $projector->setup();', implode("\n", array_filter($esdb, static fn (string $f): bool => str_contains($f, 'app:observe'))));
    }
}
