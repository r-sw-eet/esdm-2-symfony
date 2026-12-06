<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Subscription\MongoSubscriptions;
use MongoDB\Client;
use MongoDB\Database;
use PHPUnit\Framework\TestCase;

/**
 * The cursor carry-over of a renamed subscription (1001 M7 carry_over) on a real MongoDB: the new id starts at
 * the old cursor, never replays history and never moves back. Runs in the app image (`ESDM_TEST_MONGO_URL`).
 */
final class CursorCarryOverTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $mongo = getenv('ESDM_TEST_MONGO_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Client::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($mongo) || $mongo === '' || !class_exists(Client::class)) {
            self::markTestSkipped('needs the app image with ESDM_TEST_MONGO_URL');
        }
        $this->database = (new Client($mongo))->selectDatabase('esdm_carry_' . bin2hex(random_bytes(4)), ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->drop();
        }
    }

    /** Catches a rename that replays the whole history, or a carry-over that sets a running cursor back. */
    public function testARenamedSubscriptionStartsAtTheOldCursor(): void
    {
        $cursors = new MongoSubscriptions($this->database);
        $cursors->carryOver('fines', 'policy_fines_1', 7);
        self::assertSame(7, $cursors->position('policy_fines_1'), 'the new id starts where the old one stopped');

        $cursors->carryOver('fines', 'policy_fines_1', 3);
        self::assertSame(7, $cursors->position('policy_fines_1'), 'a second boot never moves it back');

        $cursors->advance('policy_loans_1', 20);
        $cursors->carryOver('loans', 'policy_loans_1', 12);
        self::assertSame(20, $cursors->position('policy_loans_1'), 'a subscription that already runs keeps its cursor');

        $cursors->carryOver('nothing', 'policy_new_1', null);
        self::assertNull($cursors->position('policy_new_1'), 'no old cursor: the new id gets its normal start');
    }
}
