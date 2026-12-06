<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use MongoDB\Client;
use PHPUnit\Framework\TestCase;

/**
 * The call log of idempotent inbound routes on a real read store: the first answer of a call stays, stored as a
 * document, as nimbus keeps it (`$setOnInsert`). Runs in the app image.
 */
final class CallLogTest extends TestCase
{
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
    }

    /** Catches a call log whose later answer overwrites the first, or that keeps the answer as JSON text. */
    public function testTheFirstAnswerOfACallStaysAsADocument(): void
    {
        $files = Fixtures::files('external-systems', 'pg');
        $ns = 'CallLogTest';
        foreach (['CallLog', 'MongoCallLog'] as $class) {
            Fixtures::load(str_replace('App\\', $ns . '\\', $files['src/Shared/External/' . $class . '.php']), $ns . '\\Shared\\External', $class);
        }
        $database = (new Client((string) getenv('ESDM_TEST_MONGO_URL')))->selectDatabase('esdm_calls_' . bin2hex(random_bytes(4)));
        try {
            $class = $ns . '\\Shared\\External\\MongoCallLog';
            $log = new $class($database);
            $log->remember('f1', ['id' => 'first']);
            $log->remember('f1', ['id' => 'second']);

            self::assertSame(['id' => 'first'], $log->seen('f1'));
            $stored = $database->selectCollection('inbound_calls')->findOne(['_id' => 'f1'], ['typeMap' => ['root' => 'array', 'document' => 'array']]);
            self::assertSame(['id' => 'first'], $stored['answer'] ?? null, 'the answer is a document, not JSON text');

            $database->selectCollection('inbound_calls')->insertOne(['_id' => 'old', 'answer' => '{"id":"older release"}']);
            self::assertSame(['id' => 'older release'], $log->seen('old'), 'an answer an older release kept as text still reads');
        } finally {
            $database->drop();
        }
    }
}
