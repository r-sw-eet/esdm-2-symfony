<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\DomainEvent;
use App\Shared\EventStore\EventSchema;
use App\Shared\EventStore\SchemaMismatch;
use App\Shared\Http\Payload;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;
use Thenativeweb\Eventsourcingdb\Client;

/**
 * The write side stores nothing its own readers refuse: items and properties are checked on input and on
 * every write against the same event schema the feeds read with (1002 section 15, family class).
 */
final class WriteSchemaTest extends TestCase
{
    private const NS = 'WriteSchemaTest';

    public static function setUpBeforeClass(): void
    {
        EsdbStandIn::define();
        if (!class_exists('Symfony\\Component\\Uid\\Uuid')) {
            eval('namespace Symfony\\Component\\Uid; final class Uuid { public static function v7(): self { return new self(); } public function toRfc4122(): string { return bin2hex(random_bytes(8)); } }');
        }
        $files = Fixtures::files('library', 'esdb');
        foreach ([
            'src/Shared/DomainViolation.php', 'src/Shared/IllegalTransition.php', 'src/Shared/ConcurrencyViolation.php', 'src/Shared/MalformedSubject.php', 'src/Shared/SubjectNotPristine.php',
            'src/Shared/EventStore/DomainEvent.php', 'src/Shared/EventStore/EventTypes.php', 'src/Shared/EventStore/SchemaMismatch.php', 'src/Shared/EventStore/EventSchema.php', 'src/Shared/EventStore/StoredEvent.php', 'src/Shared/EventStore/Write.php', 'src/Shared/EventStore/UndecodableEvent.php', 'src/Shared/EventStore/BoundaryCondition.php', 'src/Shared/EventStore/StoreConnection.php', 'src/Shared/Subscription/TransientFailure.php', 'src/Shared/Subscription/Failure.php', 'src/Shared/EventStore/EventStore.php',
            'src/Cataloging/Domain/Event/TitleEvents.php', 'src/Cataloging/Domain/TitleState.php', 'src/Cataloging/Domain/Title.php',
            'src/Cataloging/Domain/Command/CatalogTitle.php', 'src/Cataloging/Application/TitleService.php',
        ] as $path) {
            EsdbStandIn::load($files, self::NS, $path);
        }
    }

    protected function setUp(): void
    {
        Client::reset();
    }

    /** Catches a command input check that stops at the top level, so an array of the wrong items gets through. */
    public function testTheInputCheckLooksIntoItemsAndProperties(): void
    {
        $types = ['subjects' => ['array', 'string'], 'address' => ['object', ['city' => 'string', 'geo' => ['object', ['lat' => 'number']]]]];
        self::assertNull(Payload::check(['subjects' => ['a', 'b'], 'address' => ['city' => 'X', 'extra' => 1, 'geo' => ['lat' => 1.5]]], $types), 'undeclared keys are kept');
        self::assertSame(['subjects[1]', 'string'], Payload::check(['subjects' => ['a', 7, true]], $types));
        self::assertSame(['address.geo.lat', 'number'], Payload::check(['address' => ['city' => 'X', 'geo' => ['lat' => 'north']]], $types));
        self::assertSame(['subjects', 'array'], Payload::check(['subjects' => 'a'], $types));
    }

    /** Catches an emitted model whose event types forget the item type, so the reader cannot check it either. */
    public function testTheEmittedEventTypesAndCommandChecksCarryTheItemType(): void
    {
        foreach (['esdb', 'postgres'] as $target) {
            $files = Fixtures::files('library', $target);
            self::assertStringContainsString("'subjects' => ['array', 'string']", $files['src/Shared/EventStore/EventTypes.php'], $target);
            $controller = $files['src/Cataloging/Api/CatalogingController.php'];
            self::assertStringContainsString("'subjects' => ['array', 'string']", $controller, $target);
            self::assertStringContainsString("} catch (SchemaMismatch \$e) {\n                [\$status, \$body] = Errors::schemaMismatch('catalog-title', \$e);", $controller, $target);
            self::assertStringContainsString("'details' => ['errorCode' => 'SCHEMA_MISMATCH', 'command' => \$command, 'eventType' => \$error->eventType]", $files['src/Shared/Errors.php'], $target);
        }
    }

    /** Catches a command that stores an event its own readers refuse (the projection then halts on it). */
    public function testACommandNeverStoresAnEventItsReaderRefuses(): void
    {
        try {
            $this->catalog(['history', 7]);
            self::fail('stored an event with a number among its subjects');
        } catch (\Throwable $e) {
            self::assertSame(self::NS . '\\Shared\\EventStore\\SchemaMismatch', $e::class, $e->getMessage());
            self::assertStringContainsString('subjects[1] is int, the model says string', $e->getMessage());
        }
        self::assertSame([], Client::$events, 'nothing stored');

        $this->catalog(['history', 'maps']);
        self::assertCount(1, Client::$events);
        $decode = self::NS . '\\Shared\\EventStore\\EventSchema';
        $fields = constant(self::NS . '\\Shared\\EventStore\\EventTypes::FIELDS');
        $stored = Client::$events[0];
        self::assertSame(['history', 'maps'], $decode::decode(['id' => '0', 'type' => $stored->type, 'data' => $stored->data, 'subject' => '/title/x', 'time' => '2026-12-01T00:00:00Z'], $fields)->payload['subjects'] ?? null);
    }

    /** Catches a write check that only the fake store sees: the same refusal against a real PostgreSQL store. */
    public function testAPostgresStoreGetsNothingItsReaderRefuses(): void
    {
        $url = getenv('ESDM_TEST_PG_URL');
        if (!is_string($url) || $url === '' || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('needs ESDM_TEST_PG_URL and pdo_pgsql');
        }
        $image = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($image) && $image !== '') {
            require_once $image;
        }
        foreach (['StoreConnection', 'EventStore'] as $file) {
            if (!class_exists('App\\Shared\\EventStore\\' . $file, false)) {
                require_once dirname(__DIR__, 2) . '/runtime/Stores/Postgres/' . $file . '.php';
            }
        }
        $connection = new \App\Shared\EventStore\StoreConnection($url);
        $store = new \App\Shared\EventStore\EventStore($connection, 'https://test');
        $store->setup([]);
        $type = 'library.title.title-cataloged';
        $write = new \App\Shared\EventStore\Write($store, [$type => ['subjects' => ['array', 'string']]]);
        $subject = '/title/' . bin2hex(random_bytes(6));
        try {
            $write->create($subject, [new DomainEvent($type, ['subjects' => ['a', 7]])], 'corr', null);
            self::fail('stored');
        } catch (SchemaMismatch $e) {
            self::assertStringContainsString('subjects[1] is int', $e->getMessage());
        }
        self::assertSame([], iterator_to_array($store->load($subject), false));
        $write->create($subject, [new DomainEvent($type, ['subjects' => ['a', 'b']])], 'corr', null);
        $stored = iterator_to_array($store->load($subject), false);
        self::assertCount(1, $stored);
        self::assertNull(EventSchema::misfitIn($stored[0]->payload, ['subjects' => ['array', 'string']]));
    }

    /** @param list<mixed> $subjects */
    private function catalog(array $subjects): void
    {
        $service = self::NS . '\\Cataloging\\Application\\TitleService';
        $command = self::NS . '\\Cataloging\\Domain\\Command\\CatalogTitle';
        $class = self::NS . '\\Shared\\EventStore\\EventStore';
        $connection = self::NS . '\\Shared\\EventStore\\StoreConnection';
        (new $service(new $class(new $connection('http://store', 'token'), 'https://test')))->runCatalogTitle(new $command('Momo', 'Ende', '978', 'novel', 1973, $subjects, 'main', 51.0, -13.0, 'inv-1', 'A-1'), 'corr');
    }
}
