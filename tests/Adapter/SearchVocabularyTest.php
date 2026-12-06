<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\StoredEvent;
use Esdm\Generator\Tests\Extensions\Fixtures;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * The vocabulary of a search index (0009) on a real MongoDB: one document per word in
 * `<collection>_vocabulary` behind a version document, written by the emitted projector from what the
 * row holds after its write, read by the emitted finder from its copy until the version moves.
 */
final class SearchVocabularyTest extends TestCase
{
    private Database $database;
    private object $projector;
    private object $finder;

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
        $files = Fixtures::files('search', 'pg');
        Fixtures::load($files['src/Listing/Domain/Event/CompanyEvents.php'], 'App\\Listing\\Domain\\Event', 'CompanyEvents');
        $projector = Fixtures::load($files['src/Listing/ReadModel/CompaniesProjector.php'], 'SearchVocabularyTest\\Rm', 'CompaniesProjector');
        $finder = Fixtures::load($files['src/Listing/ReadModel/CompaniesFinder.php'], 'SearchVocabularyTest\\Rm', 'CompaniesFinder');
        $this->database = (new Client($url))->selectDatabase('esdm_vocabulary_' . bin2hex(random_bytes(4)));
        $this->projector = new $projector($this->database);
        $this->finder = new $finder($this->database);
        $this->projector->setup();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    public function testTheVocabularyHoldsTheWordsOfTheRowsBehindAVersion(): void
    {
        $this->listed('c1', 'Müller Metallbau', 5);
        $this->listed('c2', 'Schmidt Fräsen', 6);

        self::assertSame($this->rowWords(), $this->vocabularyDocs());
        self::assertContains('metallbau', $this->vocabularyDocs());
        self::assertGreaterThan(0, $this->version());
        self::assertSame($this->rowWords(), self::sorted($this->finder->vocabulary(false)));
    }

    /** Catches a re-handled older event whose row write the position guard refused, yet whose words went in. */
    public function testARefusedRowWriteAddsNoneOfItsWordsToTheVocabulary(): void
    {
        $this->listed('c1', 'Alpha Werkstatt', 5);
        $this->listed('c1', 'Zylinderkopf Werkstatt', 4);

        self::assertNotContains('zylinderkopf', $this->vocabularyDocs());
        self::assertSame($this->rowWords(), $this->vocabularyDocs());
    }

    /** Catches a word kept after its last row gave it up, and a reader that keeps a stale copy. */
    public function testAWordLeavesWithItsLastRowAndAReaderSeesTheNewVersion(): void
    {
        $this->listed('c1', 'Alpha Werkstatt', 5);
        $this->listed('c2', 'Alpha Beta', 6);
        self::assertContains('alpha', $this->finder->vocabulary(false));

        $this->renamed('c1', 'Gamma Werkstatt', 7);
        self::assertContains('alpha', $this->vocabularyDocs(), 'c2 still holds it');
        self::assertContains('gamma', $this->finder->vocabulary(false));

        $this->renamed('c2', 'Delta Beta', 8);
        self::assertNotContains('alpha', $this->vocabularyDocs());
        self::assertNotContains('alpha', $this->finder->vocabulary(false));
        self::assertSame($this->rowWords(), $this->vocabularyDocs());
    }

    /** Catches a vocabulary left stale by an earlier generator or a crash between a row write and its words. */
    public function testSetupMakesTheVocabularyEqualToTheRows(): void
    {
        $this->listed('c1', 'Alpha Werkstatt', 5);
        $vocabulary = $this->database->selectCollection('rm_companies_vocabulary');
        $vocabulary->insertOne(['_id' => 'verwaist']);
        $vocabulary->deleteOne(['_id' => 'alpha']);

        $this->projector->setup();

        self::assertSame($this->rowWords(), $this->vocabularyDocs());
        self::assertSame($this->rowWords(), self::sorted($this->finder->vocabulary(false)));
    }

    private function listed(string $id, string $name, int $position): void
    {
        $this->projector->projectCompanies($this->event($position, \App\Listing\Domain\Event\CompanyEvents::LISTED, [
            'id' => $id, 'slug' => $id, 'name' => $name, 'city' => 'Habel', 'district' => 'HA', 'branchCodes' => ['28.41'],
            'branchTitles' => ['Werkzeugmaschinen'], 'description' => '', 'lat' => 51.3, 'lng' => 7.4, 'listedOn' => '2026-01-01',
        ]));
    }

    private function renamed(string $id, string $name, int $position): void
    {
        $this->projector->projectCompanies($this->event($position, \App\Listing\Domain\Event\CompanyEvents::RENAMED, ['id' => $id, 'name' => $name]));
    }

    /** @param array<string, mixed> $payload */
    private function event(int $position, string $type, array $payload): StoredEvent
    {
        return new StoredEvent((string) $position, '/company/' . $payload['id'], $type, $payload, 'c', new \DateTimeImmutable());
    }

    /** @return list<string> */
    private function rowWords(): array
    {
        return self::sorted($this->database->selectCollection('rm_companies')->distinct('_words'));
    }

    /** @return list<string> */
    private function vocabularyDocs(): array
    {
        $words = [];
        foreach ($this->database->selectCollection('rm_companies_vocabulary')->find(['_id' => ['$type' => 'string']]) as $doc) {
            $words[] = $doc['_id'];
        }

        return self::sorted($words);
    }

    private function version(): int
    {
        $doc = $this->database->selectCollection('rm_companies_vocabulary')->findOne(['_id' => 0]);

        return (int) ($doc['version'] ?? 0);
    }

    /**
     * @param array<mixed> $words
     * @return list<string>
     */
    private static function sorted(array $words): array
    {
        $words = array_values(array_unique(array_map('strval', $words)));
        sort($words);

        return $words;
    }
}
