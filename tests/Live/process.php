<?php

// The process manager `loan-watch` of the library app, with a receiver of the test and a hook into each store command.

declare(strict_types=1);

namespace Kit;

use App\Process\LoanWatchProcess;
use App\Shared\EventStore\EventSchema;
use App\Shared\EventStore\EventTypes;
use App\Shared\EventStore\StoredEvent;
use App\Shared\Command\Commands;
use App\Shared\Process\Engine;
use App\Shared\Process\Instances;
use App\Shared\Process\ProcessDefinition;
use App\Shared\Subscription\Again;
use App\Shared\Subscription\MongoSubscriptions;
use App\Shared\Subscription\Runner;
use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Database;

const PM = 'pm_loan_watch_1';
const CHARGE = ['id' => 'loan-watch:l1:1:0', 'command' => 'charge-fine', 'type' => 'library.fine.charge-fine', 'data' => ['id' => 'f1', 'loanId' => 'l1', 'readerId' => 'r1', 'amount' => 200]];
const DUE = ['armingId' => 'a1', 'due' => '2020-01-01T00:00:00.000Z'];
const HALT = ['error' => 'x', 'command' => null, 'event' => ['id' => '1', 'type' => 'library.loan.loan-renewed'], 'attempts' => 3, 'since' => '2026-01-01T00:00:00.000Z'];
const RENEWED = ['library.loan.loan-renewed', ['remindAt' => '2099-01-01T00:00:00.000Z', 'dueAt' => '2099-02-01T00:00:00.000Z']];
const OVERDUE = ['library.loan.loan-overdue', []];
const HELD = ['library.loan.hold-placed', ['heldFor' => 'r2']];
const OPENED = ['library.loan.loan-opened', ['copyId' => 'c1', 'readerId' => 'r1', 'email' => 'a@b.example', 'title' => 'T', 'status' => 'open', 'remindAt' => '2099-01-01T00:00:00.000Z', 'dueAt' => '2099-02-01T00:00:00.000Z']];
const RETURNED = ['library.loan.loan-returned', []];

/** @param array{0: string, 1: array<string, mixed>} $of */
function event(array $of, int $n, string $instance = 'l1'): StoredEvent
{
    return StoredEvent::fromArray(['id' => (string) $n, 'subject' => '/loan/' . $instance, 'type' => $of[0], 'data' => ['id' => $instance] + $of[1], 'time' => sprintf('2026-01-01T00:00:%02d.000Z', $n)]);
}

function instances(): Instances
{
    return new Instances(database(), 'loan-watch');
}

function records(string $name = 'pm_loan_watch'): Collection
{
    return database()->selectCollection($name, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

/** A client the hooks of the test do not see themselves. @param array<string, mixed> $update */
function aside(array $update, string $instance = 'l1'): void
{
    static $client = [];
    $client[posix_getpid()] ??= new Client((string) getenv('MONGO_URL'), ['appName' => 'aside' . posix_getpid()]);
    $client[posix_getpid()]->selectDatabase((string) getenv('MONGO_DB'))->selectCollection('pm_loan_watch')->updateOne(['_id' => $instance], $update);
}

/** The next writes to the records lose their connection. */
function loseWrites(int $times = 1, string $app = ''): void
{
    $app = $app === '' ? 'kit' . posix_getpid() : $app;
    failMongo(['update', 'findAndModify'], $times, ['closeConnection' => true, 'appName' => $app, 'namespace' => getenv('MONGO_DB') . '.pm_loan_watch']);
}

/** BASE with the given fields; a field given as null with `$without` is left out. @param array<string, mixed> $with @param list<string> $without */
function base(array $with = [], array $without = []): void
{
    $doc = array_diff_key($with + ['_id' => 'l1', 'state' => ['id' => 'l1'], 'position' => 1, 'retired' => false, 'retiredAt' => null, 'timers' => [], 'nextDue' => null, 'outbox' => [], 'halted' => null], array_flip($without));
    if (($doc['timers'] ?? []) !== [] && array_key_exists('nextDue', $doc) && $doc['nextDue'] === null) {
        $doc['nextDue'] = min(array_column($doc['timers'], 'due'));
    }
    $doc['timers'] = (object) ($doc['timers'] ?? []);
    instances()->setup();
    records()->replaceOne(['_id' => $doc['_id']], $doc, ['upsert' => true]);
}

/** @return array<string, mixed>|null */
function record(string $instance = 'l1'): ?array
{
    return records()->findOne(['_id' => $instance]);
}

/** @return list<array<string, mixed>> */
function inbox(): array
{
    return array_values(iterator_to_array(records('pm_loan_watch_inbox')->find([], ['sort' => ['position' => 1]])));
}

/**
 * @param (\Closure(string, array<string, mixed>, string): void)|null $send
 * @param (\Closure(string): void)|null $onStep runs in each step with its trigger
 */
function engine(\Closure|Commands|null $send = null, ?\Closure $onStep = null, ?\Closure $newest = null): Engine
{
    $send ??= static fn (string $command, array $data, string $id) => note('sent ' . $id);

    return new Engine([new Watch($onStep ?? static fn () => null)], database(), $send instanceof Commands ? $send : new Bus($send), static fn (string $level, string $line) => file_put_contents(notes() . '.log', strtoupper($level) . ' ' . $line . "\n", FILE_APPEND), $newest ?? static fn (): int => -1);
}

/**
 * Runs the manager on the runner in a process of its own, as the worker role does.
 *
 * @param \Closure(string, array<string, mixed>, string): void $send
 * @param (\Closure(string): void)|null $onStep
 * @param list<string> $managers the names it runs under
 * @param bool $strict checks the events by their schema
 */
function startEngine(\Closure $send, ?\Closure $onStep = null, float $speed = 1, array $managers = ['loan-watch'], bool $strict = false): int
{
    store()->setup();
    foreach ($managers as $name) {
        (new Instances(database(), $name))->setup();
        stored()->ensure([\App\Shared\Subscription\Failure::subscriptionId('pm', $name) => 'beginning'], static fn (): ?int => null);
    }

    return background(static function (MongoSubscriptions $stored, \Closure $log, Database $database) use ($send, $onStep, $managers, $strict): array {
        $engine = new Engine(array_map(static fn (string $name): Watch => new Watch($onStep ?? static fn () => null, $name), $managers), $database, new Bus($send), $log, static function (): int {
            // a connection of its own: the test had one before the fork
            static $own = null;
            $own ??= new \App\Shared\EventStore\EventStore(connection(), 'https://it');

            return $own->head();
        });
        $runner = new Runner($engine->subscriptions(static fn (array $event): StoredEvent => $strict ? EventSchema::decode($event, EventTypes::FIELDS) : StoredEvent::fromArray($event)), $stored, $log);
        $engine->attach($runner);

        return [$runner, static fn (array $task): mixed => isset($task['pm']) ? $engine->work($task) : $runner->work($task)];
    }, $speed);
}

/** Handles one feed event as the lane does, without its pauses. */
function handle(Engine $engine, StoredEvent $event): mixed
{
    do {
        $result = ($engine->subscriptions(static fn (array $e): StoredEvent => StoredEvent::fromArray($e))[0]->handle)($event);
    } while ($result instanceof Again);

    return $result;
}

/** One tick: what is due once the feed has reached the mark, what is owed and what is parked, one after the other. */
function tick(Engine $engine, ?int $reached = PHP_INT_MAX): void
{
    $work = static fn (string $do, string $instance = '', array $more = []): mixed => $engine->work(['pm' => 'loan-watch', 'do' => $do, 'instance' => $instance] + $more);
    $scan = static fn (): array => $work('scan', '', ['after' => '', 'settle' => true, 'until' => $engine->mayFireUntil('loan-watch', $reached)]);
    $found = $scan();
    if ($engine->wantsMark('loan-watch', $found, $reached)) {
        $engine->marked('loan-watch', $work('mark', '', ['reached' => $reached === PHP_INT_MAX ? -1 : $reached]));
        $found = $scan();
    }
    foreach ($found['due'] as $instance) {
        $work('fire', (string) $instance, ['until' => $found['until']]);
    }
    foreach (array_keys($scan()['owed']) as $instance) {
        $work('dispatch', (string) $instance);
    }
    foreach ($found['parked'] as $instance) {
        $work('drain', (string) $instance);
    }
}

function dispatch(Engine $engine, string $instance = 'l1'): mixed
{
    return $engine->work(['pm' => 'loan-watch', 'do' => 'dispatch', 'instance' => $instance]);
}

final class Bus implements Commands
{
    public function __construct(private readonly \Closure $send)
    {
    }

    public function route(string $type, \App\Shared\Http\Payload $payload, string $correlationId, ?string $causation = null): string
    {
        ($this->send)(substr((string) strrchr($type, '.'), 1), $payload->fields(['type' => 'object']), $correlationId);

        return '';
    }
}

/** The real loan-watch; `$onStep` runs first in each step. */
final class Watch implements ProcessDefinition
{
    /** What every step emits in place of the real commands. */
    public static ?\Closure $emit = null;
    private readonly LoanWatchProcess $real;

    public function __construct(private readonly \Closure $onStep, private readonly string $name = 'loan-watch')
    {
        $this->real = new LoanWatchProcess();
    }

    public function name(): string
    {
        return $this->name;
    }

    public function feedTypes(): array
    {
        return $this->real->feedTypes();
    }

    public function commandTypes(): array
    {
        return $this->real->commandTypes();
    }

    public function startsWith(string $event): bool
    {
        return $this->real->startsWith($event);
    }

    public function correlationField(): string
    {
        return $this->real->correlationField();
    }

    public function initialState(string $key): array
    {
        return $this->real->initialState($key);
    }

    public function reacts(string $trigger): bool
    {
        return $this->real->reacts($trigger);
    }

    public function condition(string $trigger, array $state, ?array $event): bool
    {
        ($this->onStep)($trigger);

        return $this->real->condition($trigger, $state, $event);
    }

    public function set(string $trigger, array $state, ?array $event): array
    {
        return $this->real->set($trigger, $state, $event);
    }

    public function cancelTimers(string $trigger): array
    {
        return $this->real->cancelTimers($trigger);
    }

    public function setTimers(string $trigger): array
    {
        return $this->real->setTimers($trigger);
    }

    public function due(string $timer, array $state, \DateTimeImmutable $triggerTime): ?\DateTimeImmutable
    {
        return $this->real->due($timer, $state, $triggerTime);
    }

    public function emit(string $trigger, array $state, ?array $event): array
    {
        return self::$emit !== null ? (self::$emit)() : $this->real->emit($trigger, $state, $event);
    }

    public function ends(array $state): bool
    {
        return $this->real->ends($state);
    }
}
