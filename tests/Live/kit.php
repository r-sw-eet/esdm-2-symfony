<?php

// Loaded into a generated app under test, before the body of the test: helpers on the real stores of the app.

declare(strict_types=1);

namespace Kit;

use App\Kernel;
use App\Shared\Command\CommandRouter;
use App\Shared\Command\Commands;
use App\Shared\Console\ObserveCommand;
use App\Shared\Console\WorkerCommand;
use App\Shared\EventStore\DomainEvent;
use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\EventStream;
use App\Shared\EventStore\StoreConnection;
use App\Shared\EventStore\StoredEvent;
use App\Shared\Http\Payload;
use App\Shared\Rows\AppTables;
use App\Shared\Rows\ReadTable;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\Feed;
use App\Shared\Subscription\MongoSubscriptions;
use App\Shared\Subscription\Pool;
use App\Shared\Subscription\Runner;
use App\Shared\Subscription\Subscription;
use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

require __DIR__ . '/clock.php';
require __DIR__ . '/wire.php';

// A warning inside the app is a bug of the app.
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if ((error_reporting() & $level) === 0) {
        return false;
    }

    throw new \ErrorException($message, 0, $level, $file, $line);
});

function kernel(): BaseKernel
{
    $kernels = &kernels();
    $pid = posix_getpid();
    if (!isset($kernels[$pid])) {
        $kernels[$pid] = new OpenKernel('prod', false);
        $kernels[$pid]->boot();
    }

    return $kernels[$pid];
}

/** @return array<int, BaseKernel> by process */
function &kernels(): array
{
    static $kernels = [];

    return $kernels;
}

/** The app with the services a test asks for by name. */
final class OpenKernel extends BaseKernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    private const OPENED = [WorkerCommand::class, ObserveCommand::class, EventStore::class];

    public function getProjectDir(): string
    {
        return \dirname((string) (new \ReflectionClass(Kernel::class))->getFileName(), 2);
    }

    public function process(ContainerBuilder $container): void
    {
        foreach (self::OPENED as $id) {
            $container->getDefinition($id)->setPublic(true);
        }
        $container->setDefinition(Sender::class, (new Definition(Sender::class, [new Reference('.inner')]))->setPublic(true)->setDecoratedService(Commands::class));
    }
}

/** The route of every command of a test: it notes what a reaction sends, and a test may stand in for the app. */
final class Sender implements Commands
{
    /** @var (\Closure(string, array<string, mixed>, ?string): void)|null runs before the command */
    public static ?\Closure $first = null;

    /** Whether the command goes on to the app. */
    public static bool $goesOn = true;

    public function __construct(private readonly Commands $inner)
    {
    }

    public function route(string $type, Payload $payload, string $correlationId, ?string $causation = null): string
    {
        if ($causation !== null) {
            [$schema] = (new \ReflectionMethod(CommandRouter::class, 'input'))->invoke(null, $type);
            // the fields as the command takes them, its defaults filled in
            $data = $payload->issues($schema) === [] ? $payload->fields($schema) : $payload->fields(['type' => 'object']);
            file_put_contents(notes() . '.sent', json_encode(['type' => $type, 'data' => $data, 'correlation' => $correlationId, 'causation' => $causation], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
            if (self::$first !== null) {
                (self::$first)($type, $data, $causation);
            }
        }

        return self::$goesOn ? $this->inner->route($type, $payload, $correlationId, $causation) : '';
    }
}

function commands(): Commands
{
    return kernel()->getContainer()->get(Sender::class);
}

/** @return list<array{type: string, data: array<string, mixed>, correlation: string, causation: string}> what the reactions sent, in every process */
function sent(): array
{
    return array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), is_file(notes() . '.sent') ? file(notes() . '.sent', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : []);
}

/** What a worker does before it reads: the store's tables and the rows of the read models. */
function boot(): void
{
    store()->setup();
    kernel()->getContainer()->get(WorkerCommand::class)->upgrade(static fn (string $line) => null);
}

/** Every subscription of the app has its start, so the app takes commands. */
function started(): void
{
    kernel()->getContainer()->get(WorkerCommand::class)->start();
}

/** @return array<string, Subscription> the subscriptions of the app itself, by id */
function wired(): array
{
    $command = kernel()->getContainer()->get(ObserveCommand::class);

    return array_column(array_map(static fn (Subscription $s): array => [$s->id, $s], (new \ReflectionMethod($command, 'all'))->invoke($command)), 1, 0);
}

/** Runs subscriptions of the app itself in a process of their own. */
function feed(string ...$ids): int
{
    return background(static function (MongoSubscriptions $stored, \Closure $log) use ($ids): array {
        $runner = new Runner(array_values(array_intersect_key(wired(), array_flip($ids))), $stored, $log);

        return [$runner, $runner->work(...)];
    });
}

/** Waits until the subscription is done with every event stored so far. */
function settled(string $id, int $ms = 30_000): void
{
    $head = store()->head();
    try {
        until(static fn (): bool => (stored()->load($id) ?? -1) >= $head, $ms);
    } catch (\RuntimeException $e) {
        throw new \RuntimeException($e->getMessage() . ': ' . json_encode(status($id)), 0, $e);
    }
}

/** @param array<string, mixed> $data an event as the store hands it over */
function storeEvent(string $type, string $subject, array $data, int $position): StoredEvent
{
    return StoredEvent::fromArray(['id' => (string) $position, 'type' => $type, 'subject' => $subject, 'data' => $data, 'time' => '2026-01-01T00:00:00.000Z', 'source' => 'https://it', 'correlation' => null, 'causation' => null]);
}

/** @param array<string, mixed> $data hands an event to every subscription of the app that takes it, as its lane does */
function handOver(string $type, string $subject, array $data, int $position): void
{
    foreach (wired() as $subscription) {
        if (in_array($type, $subscription->types, true)) {
            ($subscription->handle)(storeEvent($type, $subject, $data, $position));
        }
    }
}

/** @return list<StoredEvent> every stored event, in the order of the store */
function events(?string $type = null): array
{
    $found = [];
    foreach (store()->recent(1000) as $row) {
        foreach (store()->load('/' . $row['aggregate'] . '/' . $row['aggregate_id']) as $event) {
            if ($type === null || $event->type === $type) {
                $found[(int) $event->id] = $event;
            }
        }
    }
    ksort($found);

    return array_values($found);
}

/** @return list<array<string, mixed>> every event as the store holds it */
function raw(): array
{
    return onPostgres()
        ? sql('SELECT * FROM eventstore ORDER BY id')
        : iterator_to_array(connection()->read('/api/v2/data/read-events', ['subject' => '/', 'options' => ['recursive' => true]], 'event'), false);
}

/** @return list<array<string, mixed>> */
function sql(string $query): array
{
    return besideStore()->query($query)->fetchAll(\PDO::FETCH_ASSOC);
}

/** Any number of statements on the event store's database, as somebody beside the app. */
function change(string $statements): void
{
    besideStore()->exec($statements);
}

/** A connection to PostgreSQL that is not the app's, always the real one. */
function besideStore(): \PDO
{
    static $open = [];
    static $url = null;
    $url ??= (string) getenv('DATABASE_URL');

    return $open[posix_getpid()] ??= pdo($url);
}

function pdo(string $url): \PDO
{
    $at = parse_url($url);

    return new \PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $at['host'], $at['port'] ?? 5432, ltrim($at['path'], '/')), $at['user'], $at['pass']);
}

/** A variable of the environment, for this process and those it starts; the app opened next has it. */
function env(string $name, string $value): void
{
    if ($name === 'DATABASE_URL') {
        besideStore();
    }
    putenv($name . '=' . $value);
    $_ENV[$name] = $_SERVER[$name] = $value;
}

/**
 * Runs calls at the same time, each in a process of its own, once all of them are `ready`.
 *
 * @param array<string|int, \Closure(): mixed> $calls
 * @param (\Closure(string|int): void)|null $ready runs in the process before its call
 * @param (\Closure(): void)|null $now runs here when all are ready
 * @return array<string|int, mixed> what each returned, or its error as a text
 */
function together(array $calls, ?\Closure $ready = null, ?\Closure $now = null): array
{
    $at = notes() . '.together' . hrtime(true);
    $pids = [];
    foreach ($calls as $name => $call) {
        $pids[$name] = fork();
        if ($pids[$name] !== 0) {
            continue;
        }
        try {
            if ($ready !== null) {
                $ready($name);
            }
            touch($at . '.ready.' . $name);
            until(static fn (): bool => is_file($at . '.go'), 60_000);
            $result = $call();
        } catch (\Throwable $e) {
            $result = $e::class . ': ' . $e->getMessage();
        }
        file_put_contents($at . '.' . $name, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        posix_kill(posix_getpid(), SIGKILL);
    }
    until(static fn (): bool => count((array) glob($at . '.ready.*')) === count($calls), 60_000);
    if ($now !== null) {
        $now();
    }
    touch($at . '.go');
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }

    return array_map(static fn (string|int $name): mixed => json_decode((string) file_get_contents($at . '.' . $name), true, 512, JSON_THROW_ON_ERROR), array_combine(array_keys($calls), array_keys($calls)));
}

/** @return array{code: int, answer: mixed, output: string, errors: string} the maintenance command of the app */
function ops(string ...$arguments): array
{
    $at = notes() . '.ops' . hrtime(true);
    $process = proc_open(['php', 'bin/console', 'app:ops', '--no-debug', ...$arguments], [1 => ['file', $at, 'w'], 2 => ['file', $at . '.err', 'w']], $pipes, kernel()->getProjectDir());
    $code = proc_close($process);
    $output = (string) file_get_contents($at);

    return ['code' => $code, 'answer' => json_decode($output, true), 'output' => $output, 'errors' => (string) file_get_contents($at . '.err')];
}

/** The child would read the answers of every connection that is open, so there is none. */
function fork(): int
{
    if (onPostgres()) {
        foreach (kernels() as $kernel) {
            $kernel->getContainer()->get(EventStore::class)->close();
        }
        foreach (stores() as $store) {
            $store->close();
        }
    }

    return \pcntl_fork();
}

/** @return array{0: string, 1: float, 2: ?\Throwable} how the rule classifies the failure of a call, or `passes`, and its time in ms */
function judge(\Closure $call): array
{
    $from = microtime(true);
    $error = null;
    try {
        $call();
    } catch (\Throwable $error) {
    }

    return [$error === null ? 'passes' : (Failure::isMisconfigured($error) ? 'misconfigured' : (Failure::isTransient($error) ? 'transient' : 'fatal')), (microtime(true) - $from) * 1000, $error];
}

/** Puts rows in place of those of a read model, with the derived fields of this release. @param list<array<string, mixed>> $rows */
function fill(string $collection, array $rows): void
{
    rows($collection)->deleteMany([]);
    if ($rows !== []) {
        rows($collection)->insertMany(array_map(static fn (array $row, int $n): array => $row + ['_position' => $n + 1], $rows, array_keys($rows)));
    }
    rows(ReadTable::MARKS)->deleteOne(['_id' => $collection]);
    tables()[$collection]->upgrade(static fn (string $line) => null);
}

function rows(string $collection): Collection
{
    return database()->selectCollection($collection, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

/** @return array<string, ReadTable> the read models of the app, by collection */
function tables(): array
{
    return array_column(array_map(static fn (ReadTable $t): array => [$t->name, $t], (new AppTables(database()))->all()), 1, 0);
}

/** @return array{status: int, body: mixed, headers: array<string, list<string|null>>} the answer of the app to one request */
function call(string $method, string $path, mixed $body = null, array $headers = []): array
{
    $server = ['CONTENT_TYPE' => 'application/json'];
    foreach ($headers as $name => $value) {
        $server['HTTP_' . strtoupper(strtr($name, '-', '_'))] = $value;
    }
    $content = $body === null || is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    $request = Request::create('http://it' . $path, $method, server: $server, content: $content);
    $response = kernel()->handle($request);

    return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true) ?? $response->getContent(), 'headers' => $response->headers->all()];
}

function get(string $path, array $headers = []): array
{
    return call('GET', $path, null, $headers);
}

function post(string $path, mixed $body, array $headers = []): array
{
    return call('POST', $path, $body, $headers);
}

/** The answer as the app wrote it. */
function text(string $path): string
{
    return (string) kernel()->handle(Request::create('http://it' . $path))->getContent();
}

/** @return list<string> what the app wrote to its standard error, in every process of the test */
function printed(): array
{
    return explode("\n", (string) file_get_contents('/proc/self/fd/2'));
}

/** Waits until the check holds; a check that never does ends the test with what it was. */
function until(\Closure $check, int $ms = 20_000): mixed
{
    $until = microtime(true) + $ms / 1000;
    while (true) {
        $value = $check();
        if ($value !== false && $value !== null) {
            return $value;
        }
        if (microtime(true) > $until) {
            throw new \RuntimeException(sprintf('not within %d ms', $ms));
        }
        usleep(20_000);
    }
}

// ---- one subscription of a test on the real stores

const SUBSCRIPTION = 'it_rows_1';

function database(): Database
{
    // one client per process: two processes on one inherited connection read each other's answers
    static $databases = [];
    $pid = posix_getpid();

    return $databases[$pid] ??= (new Client((string) getenv('MONGO_URL'), ['appName' => 'kit' . $pid]))->selectDatabase((string) getenv('MONGO_DB'));
}

function onPostgres(): bool
{
    return method_exists(EventStore::class, 'servedOn');
}

function connection(): StoreConnection
{
    return onPostgres() ? new StoreConnection((string) getenv('DATABASE_URL')) : new StoreConnection((string) getenv('ESDB_URL'), (string) getenv('ESDB_API_TOKEN'));
}

function store(): EventStore
{
    $stores = &stores();

    return $stores[posix_getpid() . getenv(onPostgres() ? 'DATABASE_URL' : 'ESDB_URL')] ??= new EventStore(connection(), 'https://it');
}

/** @return array<string, EventStore> */
function &stores(): array
{
    static $stores = [];

    return $stores;
}

function stored(): MongoSubscriptions
{
    return new MongoSubscriptions(database());
}

/** @return array<string, mixed>|null the status and the cursor of a subscription as the read store has them */
function status(string $id = SUBSCRIPTION): ?array
{
    return stored()->find($id);
}

/** Creates the stores of a test; the positions of its events start at 1 on both targets. */
function prepare(): void
{
    store()->setup();
    if (!onPostgres()) {
        append('/filler/1', 'test.it.filler');
    }
    stored()->ensure([SUBSCRIPTION => 'beginning'], static fn (): ?int => null);
}

/** @param array<string, mixed> $data */
function append(string $subject, string $type = 'test.row.a', array $data = ['n' => 1]): void
{
    store()->append($subject, [new DomainEvent($type, $data)], 'c');
}

/** FEED3: three events on three subjects. */
function feed3(): void
{
    prepare();
    foreach ([1, 2, 3] as $n) {
        append('/row/' . $n, data: ['n' => $n]);
    }
}

/** What a handler did, told to the test across the processes. */
function note(string $line): void
{
    file_put_contents(notes(), $line . "\n", FILE_APPEND | LOCK_EX);
}

/** @return list<string> */
function noted(): array
{
    return is_file(notes()) ? explode("\n", trim((string) file_get_contents(notes()))) : [];
}

function notes(): string
{
    return dirname((string) getenv('OPS_HEARTBEAT')) . '/notes';
}

/** @return int how often this line was noted before and now */
function nth(string $line): int
{
    note($line);

    return count(array_keys(noted(), $line, true));
}

/**
 * Starts the subscription in a process of its own, as the worker role runs it.
 *
 * @param \Closure(StoredEvent): mixed $handle
 * @param array{id?: string, subject?: string, key?: \Closure(StoredEvent): ?string, check?: \Closure, types?: list<string>, speed?: float} $with
 * @return int its process
 */
function subscribe(\Closure $handle, array $with = []): int
{
    return background(static fn (MongoSubscriptions $stored, \Closure $log): array => [$runner = new Runner([new Subscription(
        $with['id'] ?? SUBSCRIPTION,
        $with['subject'] ?? '/',
        $with['types'] ?? ['test.row.a'],
        $with['check'] ?? StoredEvent::fromArray(...),
        $with['key'] ?? static fn (StoredEvent $e): string => $e->subject,
        $handle,
    )], $stored, $log), $runner->work(...)], (float) ($with['speed'] ?? 1));
}

/**
 * Runs a runner in a process of its own, with the clock that many times as fast.
 *
 * @param \Closure(MongoSubscriptions, \Closure, Database): array{0: Runner, 1: \Closure} $make
 * @return int its process
 */
function background(\Closure $make, float $speed = 1): int
{
    putenv('KIT_START=' . sprintf('%.6F', \microtime(true)));
    putenv('KIT_SPEED=' . $speed);
    putenv('KIT_AHEAD_FILE=' . notes() . '.ahead');
    $pid = fork();
    if ($pid > 0) {
        return $pid;
    }
    posix_setsid();
    $log = static function (string $level, string $line): void {
        file_put_contents(notes() . '.log', strtoupper($level) . ' ' . $line . "\n", FILE_APPEND);
    };
    $database = (new Client((string) getenv('MONGO_URL'), ['appName' => 'worker']))->selectDatabase((string) getenv('MONGO_DB'));
    [$runner, $work] = $make(new MongoSubscriptions($database), $log, $database);
    $connection = connection();
    $store = new EventStore($connection, 'https://it');
    $runner->run(new Pool(Runner::PROCESSES, $work, (new Feed($store, onPostgres() ? new EventStream($store) : new EventStream($connection)))->serve(...)));
    posix_kill(0, SIGKILL);
    exit(0);
}

function stop(int $pid, int $signal = SIGTERM): void
{
    posix_kill($signal === SIGKILL ? -$pid : $pid, $signal);
    pcntl_waitpid($pid, $status);
}

/** The next commands of these kinds fail on the server. @param list<string> $commands @param array<string, mixed> $how */
function failMongo(array $commands, int $times, array $how): void
{
    (new Client((string) getenv('MONGO_URL'), ['appName' => 'faults']))->selectDatabase('admin')->command(['configureFailPoint' => 'failCommand', 'mode' => $times === 0 ? 'off' : ['times' => $times], 'data' => ['failCommands' => $commands] + $how]);
}

/** The clock of the subscription jumps. */
function advance(int $ms): void
{
    file_put_contents(notes() . '.ahead', (string) ((int) @file_get_contents(notes() . '.ahead') + $ms));
}

/** @return list<string> the log of the subscription */
function logged(): array
{
    return is_file(notes() . '.log') ? explode("\n", trim((string) file_get_contents(notes() . '.log'))) : [];
}

/** @return array<string, mixed> the status once it has this state, and this position when given */
function untilState(string $state, ?int $position = null): array
{
    return until(static function () use ($state, $position): ?array {
        $status = status();

        return ($status['state'] ?? null) === $state && ($position === null || $status['position'] === $position) ? $status : null;
    });
}

/** @return list<string> the subscriptions of the app itself */
function declared(): array
{
    $body = get('/health/subscriptions')['body'];

    return array_column($body['subscriptions'] ?? $body, 'id');
}

// ---- commands of the read store, as the driver of this process sends them

/** Runs `$do` right before the n-th command of this kind on the collection, on this process's connection. */
function before(string $command, string $collection, \Closure $do, int $nth = 1): void
{
    hooks()->before[] = [$command, $collection, $nth, $do];
}

/** Runs `$do` right after each command of this kind on the collection. */
function after(string $command, string $collection, \Closure $do): void
{
    hooks()->after[] = [$command, $collection, $do];
}

function hooks(): Hooks
{
    static $hooks = null;
    if ($hooks === null) {
        $hooks = new Hooks();
        \MongoDB\Driver\Monitoring\addSubscriber($hooks);
    }

    return $hooks;
}

/** Forgets the hooks of the test. */
function heal(): void
{
    hooks()->before = hooks()->after = [];
}

/** Notes every read from here on; `reads()` gives them. */
function watchReads(): void
{
    hooks()->reads = [];
}

/** @return list<array{op: string, collection: string, command: array<string, mixed>, docs: list<array<string, mixed>>}> the reads since the last look */
function reads(): array
{
    $reads = hooks()->reads ?? [];
    hooks()->reads = [];

    return $reads;
}

final class Hooks implements CommandSubscriber
{
    /** @var list<array{op: string, collection: string, command: array<string, mixed>, docs: list<array<string, mixed>>}>|null */
    public ?array $reads = null;
    /** @var array<string, array<string, mixed>> */
    private array $sent = [];
    /** @var list<array{0: string, 1: string, 2: int, 3: \Closure}> */
    public array $before = [];
    /** @var list<array{0: string, 1: string, 2: \Closure(object): void}> */
    public array $after = [];
    /** @var array<string, int> */
    public array $seen = [];
    /** @var array<string, string> */
    private array $of = [];
    private bool $quiet = false;

    public function commandStarted(CommandStartedEvent $event): void
    {
        $command = $event->getCommandName();
        $collection = $command === 'getMore' ? $event->getCommand()->collection : $event->getCommand()->{$command} ?? null;
        if ($this->quiet || !is_string($collection)) {
            return;
        }
        // a step and a parked event are written with this command
        $command = $command === 'findAndModify' && str_starts_with($collection, 'pm_') ? 'update' : $command;
        $this->of[$event->getRequestId()] = $command . ' ' . $collection;
        if ($this->reads !== null) {
            $this->sent[$event->getRequestId()] = json_decode((string) json_encode($event->getCommand()), true);
        }
        $nth = $this->seen[$command . ' ' . $collection] = ($this->seen[$command . ' ' . $collection] ?? 0) + 1;
        $sent = $event->getCommand();
        $this->quietly(function () use ($command, $collection, $nth, $sent): void {
            foreach ($this->before as [$c, $of, $n, $do]) {
                if ($c === $command && $of === $collection && ($n === $nth || $n === 0)) {
                    $do($nth, $sent);
                }
            }
        });
    }

    public function commandSucceeded(CommandSucceededEvent $event): void
    {
        $of = $this->of[$event->getRequestId()] ?? null;
        unset($this->of[$event->getRequestId()]);
        if ($this->quiet || $of === null) {
            return;
        }
        $reply = $event->getReply();
        if ($this->reads !== null && in_array(strtok($of, ' '), ['find', 'aggregate', 'getMore', 'distinct', 'count'], true)) {
            $docs = json_decode((string) json_encode($reply->cursor->firstBatch ?? $reply->cursor->nextBatch ?? $reply->values ?? []), true);
            $this->reads[] = ['op' => strtok($of, ' '), 'collection' => substr($of, strpos($of, ' ') + 1), 'command' => $this->sent[$event->getRequestId()] ?? [], 'docs' => $docs];
        }
        $this->told($of, $reply);
    }

    public function commandFailed(CommandFailedEvent $event): void
    {
        $of = $this->of[$event->getRequestId()] ?? null;
        unset($this->of[$event->getRequestId()]);
        // a duplicate key fails this command, where an update tells it in its answer
        if (!$this->quiet && $of !== null && $event->getCommandName() === 'findAndModify') {
            $this->told($of, $event->getReply());
        }
    }

    private function told(string $of, object $reply): void
    {
        $this->quietly(function () use ($of, $reply): void {
            foreach ($this->after as [$command, $collection, $do]) {
                if ($command . ' ' . $collection === $of) {
                    $do($reply);
                }
            }
        });
    }

    private function quietly(\Closure $do): void
    {
        $this->quiet = true;
        try {
            $do();
        } finally {
            $this->quiet = false;
        }
    }
}
