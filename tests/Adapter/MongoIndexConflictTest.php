<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Subscription\Failure;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * MongoDB 7 answers a createIndex conflict with 86 (same name, other keys) or 85 (same keys, other
 * name), never 68; each is a configuration error. 68 stays proven through the classifier alone.
 */
final class MongoIndexConflictTest extends TestCase
{
    private Database $database;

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
        $this->database = (new Client($url))->selectDatabase('esdm_index_' . bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    /** Catches a classifier without 85 or 86: a boot whose index the store holds otherwise would retry for ever. */
    public function testALiveIndexConflictIsAConfigurationError(): void
    {
        $rows = $this->database->selectCollection('rows');
        $rows->createIndex(['a' => 1], ['name' => 'by_a']);
        $conflict = static function (array $keys, string $name) use ($rows): array {
            try {
                $rows->createIndex($keys, ['name' => $name]);

                return ['created'];
            } catch (\Throwable $e) {
                return [$e->getCode(), Failure::isConfiguration($e) ? 'misconfigured' : Failure::classify($e, false)];
            }
        };

        self::assertSame([86, 'misconfigured'], $conflict(['b' => 1], 'by_a'), 'same name, other keys');
        self::assertSame([85, 'misconfigured'], $conflict(['a' => 1], 'a_again'), 'same keys, other name');
        $exists = new \MongoDB\Driver\Exception\ServerException('Index with name: by_a already exists', 68);
        self::assertSame(Failure::MISCONFIGURED, Failure::classify($exists, false), '68 through the classifier');
    }
}
