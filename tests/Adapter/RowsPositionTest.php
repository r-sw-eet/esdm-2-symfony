<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Rows\Rows;
use App\Shared\Subscription\Failure;
use MongoDB\Client;
use MongoDB\Collection;
use PHPUnit\Framework\TestCase;

/**
 * Rows on a real MongoDB (1001 M13): an event handled again after a restart never sets a row back.
 * Runs where `ESDM_TEST_MONGO_URL` names a server and the driver is loaded; skipped elsewhere.
 */
final class RowsPositionTest extends TestCase
{
    private Collection $rows;

    protected function setUp(): void
    {
        $url = getenv('ESDM_TEST_MONGO_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            // the driver's library only: this repo's runtime stays first for the App classes
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($url) || $url === '' || !class_exists(Client::class)) {
            self::markTestSkipped('needs ESDM_TEST_MONGO_URL and the MongoDB driver');
        }
        $this->rows = (new Client($url))->selectDatabase('esdm_rows_test')->selectCollection('rm_fines_' . bin2hex(random_bytes(4)));
        Rows::ensureIndexes($this->rows, [[['id' => 1], ['unique' => true]]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->rows)) {
            $this->rows->drop();
        }
    }

    /** Catches a row at event 7 that a re-handled event 5 writes back to "open". */
    public function testAnEventHandledAgainKeepsTheRowAtTheLaterOne(): void
    {
        Rows::upsert($this->rows, 'id', ['id' => 'f-1', 'status' => 'open'], 5);
        Rows::update($this->rows, 'id', 'f-1', ['status' => 'paid'], 7);
        self::assertSame(['paid', 7], $this->row('f-1'));

        Rows::upsert($this->rows, 'id', ['id' => 'f-1', 'status' => 'open'], 5);
        self::assertSame(['paid', 7], $this->row('f-1'));
        Rows::update($this->rows, 'id', 'f-1', ['status' => 'open'], 5);
        self::assertSame(['paid', 7], $this->row('f-1'));
        Rows::delete($this->rows, 'id', 'f-1', 5);
        self::assertSame(['paid', 7], $this->row('f-1'));

        Rows::delete($this->rows, 'id', 'f-1', 9);
        self::assertNull($this->rows->findOne(['id' => 'f-1']));
        self::assertSame(7, Rows::lastPosition($this->rows) ?? 7);
    }

    /** Catches a row of an older generator, without `_position`, that no event may change any more. */
    public function testARowWithoutAPositionTakesTheNextEvent(): void
    {
        $this->rows->insertOne(['id' => 'f-2', 'status' => 'open', 'revision' => 4]);
        Rows::update($this->rows, 'id', 'f-2', ['status' => 'paid'], 6);
        self::assertSame(['paid', 6], $this->row('f-2'));
        Rows::upsert($this->rows, 'id', ['id' => 'f-3', 'status' => 'open'], 3);
        self::assertSame(6, Rows::lastPosition($this->rows));
    }

    /** Catches a boot that waits for ever on an index the read store already holds with other options. */
    public function testAStaleIndexOfTheSameNameIsAConfigurationErrorAtBoot(): void
    {
        Rows::ensureIndexes($this->rows, [[['status' => 1], ['name' => 'status_1']]]);
        try {
            Rows::ensureIndexes($this->rows, [[['status' => 1], ['name' => 'status_1', 'unique' => true]]]);
            self::fail('the store took a second index under the same name');
        } catch (\Throwable $e) {
            self::assertSame(Failure::MISCONFIGURED, Failure::classify($e, false), $e::class . ' ' . $e->getCode() . ' ' . $e->getMessage());
        }
    }

    /** @return array{0: mixed, 1: mixed}|null */
    private function row(string $id): ?array
    {
        $doc = $this->rows->findOne(['id' => $id]);

        return $doc === null ? null : [$doc['status'], $doc[Rows::POSITION]];
    }
}
