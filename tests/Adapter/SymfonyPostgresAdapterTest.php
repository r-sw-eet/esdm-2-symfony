<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Adapter\AdapterRegistry;
use Esdm\Generator\Adapter\SymfonyEventSourcingDb\SymfonyEventSourcingDbAdapter;
use Esdm\Generator\Adapter\SymfonyPostgres\SymfonyPostgresAdapter;
use Esdm\Generator\Model\ModelFactory;
use PHPUnit\Framework\TestCase;

/** The PostgreSQL target: the shared emitter over the PostgreSQL seam, no framework above the store. */
final class SymfonyPostgresAdapterTest extends TestCase
{
    /** @return array<string, string> path => contents */
    private static function generate(bool $esdb = false): array
    {
        $documents = [
            ['kind' => 'domain', 'name' => 'todo'],
            ['kind' => 'bounded-context', 'name' => 'tasks'],
            [
                'kind' => 'aggregate',
                'name' => 'task',
                'scope' => ['boundedContext' => 'tasks'],
                'identifiedBy' => ['field' => 'task-id'],
                'state' => [
                    'type' => 'object',
                    'properties' => ['task-id' => ['type' => 'string'], 'title' => ['type' => 'string']],
                    'required' => ['task-id', 'title'],
                ],
            ],
            [
                'kind' => 'command',
                'name' => 'add-task',
                'scope' => ['boundedContext' => 'tasks', 'aggregate' => 'task'],
                'data' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title']],
                'publishes' => ['task-added'],
            ],
            [
                'kind' => 'command',
                'name' => 'delete-task',
                'scope' => ['boundedContext' => 'tasks', 'aggregate' => 'task'],
                'data' => ['type' => 'object', 'properties' => ['task-id' => ['type' => 'string']], 'required' => ['task-id']],
                'publishes' => ['task-deleted'],
            ],
            [
                'kind' => 'event',
                'name' => 'task-added',
                'scope' => ['boundedContext' => 'tasks', 'aggregate' => 'task'],
                'data' => [
                    'type' => 'object',
                    'properties' => ['task-id' => ['type' => 'string'], 'title' => ['type' => 'string']],
                    'required' => ['task-id', 'title'],
                ],
            ],
            [
                'kind' => 'event',
                'name' => 'task-deleted',
                'scope' => ['boundedContext' => 'tasks', 'aggregate' => 'task'],
                'data' => ['type' => 'object', 'properties' => ['task-id' => ['type' => 'string']], 'required' => ['task-id']],
            ],
            [
                'kind' => 'state-machine',
                'name' => 'task-lifecycle',
                'scope' => ['boundedContext' => 'tasks', 'aggregate' => 'task'],
                'initial' => 'open',
                'states' => [['name' => 'open'], ['name' => 'deleted', 'final' => true]],
                'transitions' => [['on' => 'task-deleted', 'to' => 'deleted']],
                'admits' => [['command' => 'delete-task', 'from' => ['open']]],
            ],
            [
                'kind' => 'read-model',
                'name' => 'task-list',
                'scope' => ['boundedContext' => 'tasks'],
                'schema' => [
                    'type' => 'object',
                    'properties' => ['task-id' => ['type' => 'string'], 'title' => ['type' => 'string']],
                    'required' => ['task-id'],
                ],
                'projections' => [
                    ['aggregate' => 'task', 'event' => 'task-added'],
                    ['aggregate' => 'task', 'event' => 'task-deleted'],
                ],
            ],
            [
                'kind' => 'query',
                'name' => 'list-tasks',
                'scope' => ['boundedContext' => 'tasks'],
                'readModel' => 'task-list',
                'parameters' => [],
            ],
        ];

        $model = (new ModelFactory())->create($documents);

        return ($esdb ? new SymfonyEventSourcingDbAdapter() : new SymfonyPostgresAdapter())
            ->generate($model, ['namespace' => 'App', 'appName' => 'todo'])
            ->files();
    }

    public function testEmitsTheFullApplicationFileTree(): void
    {
        $files = self::generate();

        $expected = [
            'src/Tasks/Domain/Task.php',
            'src/Tasks/Domain/TaskState.php',
            'src/Tasks/Domain/Command/AddTask.php',
            'src/Tasks/Domain/Command/DeleteTask.php',
            'src/Tasks/Application/TaskService.php',
            'src/Tasks/ReadModel/TaskListProjector.php',
            'src/Tasks/ReadModel/TaskListFinder.php',
            'src/Tasks/Api/TasksController.php',
            'src/Shared/EventStore/EventStore.php',
            'src/Shared/EventStore/EventStream.php',
            'src/Shared/EventStore/StoreConnection.php',
            'src/Dev/DevController.php',
            'src/Kernel.php',
            'config/services.yaml',
            'composer.json',
            'compose.yaml',
            'modules.json',
            'bin/role',
            'bin/ops',
            'Dockerfile',
            'README.md',
        ];
        foreach ($expected as $path) {
            self::assertArrayHasKey($path, $files, "missing {$path}");
        }
    }

    public function testTheDomainAndItsServiceAreTheOnesTheEventSourcingDbTargetEmits(): void
    {
        $postgres = self::generate();
        $esdb = self::generate(true);

        // one emitter above the store seam (1001 section 3): only the store module differs
        foreach (['src/Tasks/Domain/Task.php', 'src/Tasks/Domain/TaskState.php', 'src/Tasks/Application/TaskService.php', 'src/Tasks/ReadModel/TaskListProjector.php'] as $path) {
            self::assertSame($esdb[$path], $postgres[$path], $path);
        }
        self::assertNotSame($esdb['src/Shared/EventStore/EventStore.php'], $postgres['src/Shared/EventStore/EventStore.php']);
    }

    public function testThePostgresStoreIsTheOneEventTableWithItsLockAndChannel(): void
    {
        $files = self::generate();
        $store = $files['src/Shared/EventStore/EventStore.php'];

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS eventstore', $store);
        self::assertStringContainsString('APPEND_LOCK = 4711;', $store);
        // both roles create the schema at boot under a lock of its own, apart from the appends
        self::assertStringContainsString('SCHEMA_LOCK = 4712;', $store);
        self::assertStringContainsString("pg_advisory_xact_lock(' . self::SCHEMA_LOCK . ')", $store);
        self::assertStringContainsString("CHANNEL = 'eventstore';", $store);
        foreach ($files as $path => $contents) {
            self::assertStringNotContainsStringIgnoringCase('patchlevel\\', $contents, $path);
        }
        self::assertStringNotContainsString('patchlevel', $files['composer.json']);
    }

    public function testTheGuardedTransitionIsThePureDecidersCheck(): void
    {
        $task = self::generate()['src/Tasks/Domain/Task.php'];

        self::assertStringContainsString("self::admit('delete-task', \$state->status, ['open']);", $task);
        self::assertSame(1, substr_count($task, 'throw new IllegalTransition'));
    }

    public function testTheFormerTargetNameStillGeneratesThisTarget(): void
    {
        self::assertInstanceOf(SymfonyPostgresAdapter::class, AdapterRegistry::withDefaults()->get('symfony-patchlevel-postgres'));
    }
}
