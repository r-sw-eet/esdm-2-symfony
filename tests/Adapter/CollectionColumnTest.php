<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Adapter\SymfonyEventSourcingDb\SymfonyEventSourcingDbAdapter;
use Esdm\Generator\Adapter\SymfonyPostgres\SymfonyPostgresAdapter;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\ModelFactory;
use PHPUnit\Framework\TestCase;

/** An array column of a read model is a native list in MongoDB, the read store of both targets. */
final class CollectionColumnTest extends TestCase
{
    /** The document store carries lists natively on both targets: it must not encode, and never write null. */
    public function testDocumentReadModelKeepsTheListNative(): void
    {
        $projector = self::eventSourcingDb()['src/Sales/ReadModel/OrdersProjector.php'];
        self::assertSame($projector, self::postgres()['src/Sales/ReadModel/OrdersProjector.php']);

        self::assertStringNotContainsString('json_encode', $projector);
        self::assertStringContainsString("'labels' => \$event->payload['labels'] ?? [],", $projector);
    }

    /** @return array<string, string> */
    private static function postgres(): array
    {
        return (new SymfonyPostgresAdapter())
            ->generate(self::model(), ['namespace' => 'App', 'appName' => 'sales'])
            ->files();
    }

    /** @return array<string, string> */
    private static function eventSourcingDb(): array
    {
        return (new SymfonyEventSourcingDbAdapter())
            ->generate(self::model(), ['namespace' => 'App', 'appName' => 'sales'])
            ->files();
    }

    private static function model(): Model
    {
        $labels = ['type' => 'array', 'items' => ['type' => 'string']];

        $documents = [
            ['kind' => 'domain', 'name' => 'shop'],
            ['kind' => 'bounded-context', 'name' => 'sales'],
            [
                'kind' => 'aggregate',
                'name' => 'order',
                'scope' => ['boundedContext' => 'sales'],
                'identifiedBy' => ['field' => 'id'],
                'state' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'labels' => $labels + ['default' => []],
                        'status' => ['type' => 'string', 'default' => 'placed'],
                    ],
                    'required' => ['id', 'labels'],
                ],
            ],
            [
                'kind' => 'command',
                'name' => 'place-order',
                'scope' => ['boundedContext' => 'sales', 'aggregate' => 'order'],
                'data' => ['type' => 'object', 'properties' => ['labels' => $labels], 'required' => ['labels']],
                'publishes' => ['order-placed'],
            ],
            [
                'kind' => 'command',
                'name' => 'relabel-order',
                'scope' => ['boundedContext' => 'sales', 'aggregate' => 'order'],
                'data' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'labels' => $labels], 'required' => ['id', 'labels']],
                'publishes' => ['order-relabeled'],
            ],
            [
                'kind' => 'event',
                'name' => 'order-placed',
                'scope' => ['boundedContext' => 'sales', 'aggregate' => 'order'],
                'data' => [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'string'], 'labels' => $labels, 'status' => ['type' => 'string', 'default' => 'placed']],
                    'required' => ['id', 'labels', 'status'],
                ],
            ],
            [
                'kind' => 'event',
                'name' => 'order-relabeled',
                'scope' => ['boundedContext' => 'sales', 'aggregate' => 'order'],
                'data' => [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'string'], 'labels' => $labels],
                    'required' => ['id', 'labels'],
                ],
            ],
            [
                'kind' => 'state-machine',
                'name' => 'order-lifecycle',
                'scope' => ['boundedContext' => 'sales', 'aggregate' => 'order'],
                'initial' => 'placed',
                'states' => [['name' => 'placed']],
                'transitions' => [
                    ['on' => 'order-placed', 'to' => 'placed'],
                    ['on' => 'order-relabeled', 'to' => 'placed'],
                ],
                'admits' => [['command' => 'relabel-order', 'from' => ['placed']]],
            ],
            [
                'kind' => 'read-model',
                'name' => 'orders',
                'scope' => ['boundedContext' => 'sales'],
                'paradigm' => 'tabular',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'labels' => $labels + ['default' => []],
                        'status' => ['type' => 'string'],
                    ],
                    'required' => ['id', 'labels', 'status'],
                ],
                'projections' => [
                    ['boundedContext' => 'sales', 'aggregate' => 'order', 'event' => 'order-placed', 'rule' => 'Insert the row with its labels.'],
                    ['boundedContext' => 'sales', 'aggregate' => 'order', 'event' => 'order-relabeled', 'rule' => 'Replace the labels.'],
                ],
            ],
        ];

        return (new ModelFactory())->create($documents);
    }
}
