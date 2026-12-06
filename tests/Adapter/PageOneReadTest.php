<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use MongoDB\Client;
use MongoDB\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Page and total from ONE read (blueprint rows "page" and the single-row lookup, nimbus step 1):
 * the emitted finder builds one $facet aggregate whose items and total halves come from the same
 * store state, and no count call sits anywhere in the read side. The write-race half of the row
 * is the bench check page-total (rule 12:52). Runs where `ESDM_TEST_MONGO_URL` names a server;
 * skipped elsewhere.
 */
final class PageOneReadTest extends TestCase
{
    private Collection $rows;

    private string $databaseName;

    protected function setUp(): void
    {
        $url = getenv('ESDM_TEST_MONGO_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($url) || $url === '' || !class_exists(Client::class)) {
            self::markTestSkipped('needs ESDM_TEST_MONGO_URL and the MongoDB driver');
        }
        // a database of its own per test; the finders read their own collection name
        $this->databaseName = 'esdm_page_' . bin2hex(random_bytes(4));
        $this->rows = (new Client($url))->selectDatabase($this->databaseName)->selectCollection('rm_companies');
    }

    protected function tearDown(): void
    {
        if (isset($this->rows)) {
            (new Client((string) getenv('ESDM_TEST_MONGO_URL')))->dropDatabase($this->databaseName);
        }
    }

    /** The emitted page is one $facet aggregate: $match, $sort, then items and total from the same pipeline. */
    public function testTheEmittedPageIsOneFacetRead(): void
    {
        $finders = [
            'directory' => ['src/Listing/ReadModel/CompaniesFinder.php', 'CompaniesFinder'],
            'search' => ['src/Listing/ReadModel/CompaniesFinder.php', 'CompaniesFinder'],
            'library' => ['src/Members/ReadModel/ReadersFinder.php', 'ReadersFinder'],
        ];
        foreach ($finders as $example => [$path, $class]) {
            foreach (['pg', 'esdb'] as $target) {
                $finder = Fixtures::files($example, $target)[$path];
                $method = $this->method($finder, 'page');
                self::assertStringContainsString('$facet', $method, "$example/$target page uses one facet");
                self::assertStringContainsString('\'items\'', $method, "$example/$target facet carries the items");
                self::assertStringContainsString('\'total\'', $method, "$example/$target facet carries the total");
                self::assertStringNotContainsString('countDocuments', $method, "$example/$target page has no count call");
                self::assertStringNotContainsString('->find(', $method, "$example/$target page reads the items from the facet, not a second find");
                // the sort sits before the split, so an index can serve it
                $facet = strpos($method, '$facet');
                $sort = strpos($method, '$sort');
                self::assertLessThan($facet, $sort, "$example/$target sort sits before the facet split");
            }
        }
    }

    /** No count call anywhere in the emitted read side (finders and Rows). */
    public function testTheReadSideHasNoCountCall(): void
    {
        foreach (['directory', 'search', 'library'] as $example) {
            foreach (['pg', 'esdb'] as $target) {
                foreach (Fixtures::files($example, $target) as $path => $source) {
                    if (!str_contains($path, 'ReadModel/') && !str_contains($path, 'Query/')) {
                        continue;
                    }
                    self::assertStringNotContainsString('countDocuments', $source, "$example/$target $path");
                }
            }
        }
    }

    /** The single-row lookup answers the row and the count of every match in one read (an ambiguous key shows as a total above 1). */
    public function testTheKeyLookupCountsAndRowsInOneRead(): void
    {
        foreach (['directory' => 'CompaniesFinder'] as $example => $class) {
            foreach (['pg', 'esdb'] as $target) {
                $files = Fixtures::files($example, $target);
                $path = $files['src/Listing/ReadModel/' . $class . '.php'] ?? null;
                if ($path === null) {
                    continue;
                }
                $method = $this->method($path, 'page');
                self::assertStringContainsString('$facet', $method, "$example/$target page lookup uses the facet");

                $namespace = 'PageOneReadTest\\' . $example . $target;
                $finder = Fixtures::load($path, $namespace, $class);
                $database = (new Client((string) getenv('ESDM_TEST_MONGO_URL')))->selectDatabase($this->databaseName);
                $store = new $finder($database);

                $insert = static fn (string $id): array => ['id' => $id, 'name' => $id, '_position' => 1, '_branch' => [], '_words' => [], '_wf' => [], '_ws' => []];
                $this->rows->deleteMany([]);
                $this->rows->insertOne($insert('a'));
                $this->rows->insertOne(['id' => 'a', 'name' => 'a2', '_position' => 1, '_branch' => [], '_words' => [], '_wf' => [], '_ws' => []]);
                $this->rows->insertOne($insert('b'));

                $answer = $store->page([['op' => 'eq', 'column' => 'id', 'value' => 'a']], [['column' => 'id', 'desc' => false, 'text' => false]], 1, 0);
                self::assertSame(2, $answer['total'], "$example/$target an ambiguous key shows as a total above 1");
                self::assertCount(1, $answer['items'], "$example/$target");
            }
        }
    }

    /** The nearest read answers its ranked rows and the total in one $facet too. */
    public function testNearestCountsAndRowsInOneRead(): void
    {
        foreach (['search'] as $example) {
            foreach (['pg', 'esdb'] as $target) {
                $path = Fixtures::files($example, $target)['src/Listing/ReadModel/CompaniesFinder.php'];
                $method = $this->method($path, 'nearest');
                self::assertStringContainsString('$facet', $method, "$example/$target nearest uses one facet");
                self::assertStringNotContainsString('countDocuments', $method, "$example/$target nearest has no count call");
            }
        }
    }

    /** The emitted page answers a real store consistently under both orders and offsets. */
    public function testPageAnswersTheRealStore(): void
    {
        foreach (['directory' => 'CompaniesFinder'] as $example => $class) {
            foreach (['pg', 'esdb'] as $target) {
                $files = Fixtures::files($example, $target);
                $path = $files['src/Listing/ReadModel/' . $class . '.php'] ?? null;
                if ($path === null) {
                    continue;
                }
                $finder = Fixtures::load($path, 'PageOneReadTest\\real' . $target, $class);
                $database = (new Client((string) getenv('ESDM_TEST_MONGO_URL')))->selectDatabase($this->databaseName);
                $store = new $finder($database);

                $this->rows->deleteMany([]);
                foreach (['a', 'b', 'c', 'd'] as $id) {
                    $this->rows->insertOne(['id' => $id, 'name' => $id, '_position' => 1, '_branch' => [], '_words' => [], '_wf' => [], '_ws' => []]);
                }
                foreach ([[2, 0], [2, 2], [100, 0]] as [$limit, $offset]) {
                    $answer = $store->page([], [['column' => 'id', 'desc' => false, 'text' => false]], $limit, $offset);
                    $expected = array_slice(['a', 'b', 'c', 'd'], $offset, $limit);
                    self::assertSame($expected, array_column($answer['items'], 'id'), "$example/$target limit $limit offset $offset items");
                    self::assertSame(4, $answer['total'], "$example/$target limit $limit offset $offset total");
                }
                // an offset past the end answers empty items and the true total
                $answer = $store->page([], [['column' => 'id', 'desc' => false, 'text' => false]], 2, 4);
                self::assertSame([], $answer['items'], "$example/$target past-the-end items");
                self::assertSame(4, $answer['total'], "$example/$target past-the-end total");
            }
        }
    }

    /**
     * @return string the body of one method of an emitted class
     */
    private function method(string $source, string $name): string
    {
        $start = strpos($source, 'function ' . $name . '(');
        self::assertNotFalse($start, "method $name not emitted");
        $end = strpos($source, "\n    }", $start);

        return substr($source, $start, $end === false ? strlen($source) - $start : $end - $start);
    }
}
