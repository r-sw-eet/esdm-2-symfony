<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Symfony;

use Esdm\Generator\Adapter\Adapter;
use Esdm\Generator\Adapter\Common\Boundaries;
use Esdm\Generator\Adapter\Common\ConcurrencySpec;
use Esdm\Generator\Adapter\Common\ExternalSpec;
use Esdm\Generator\Adapter\Common\FrankenPhp;
use Esdm\Generator\Adapter\Common\Processes;
use Esdm\Generator\Adapter\Common\QuerySpec;
use Esdm\Generator\Adapter\Common\Runtime;
use Esdm\Generator\Adapter\Common\Modules;
use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Mapping;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Boundary;
use Esdm\Generator\Model\BoundedContext;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\EventExample;
use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Lifecycle;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\Policy;
use Esdm\Generator\Model\ProcessManager;
use Esdm\Generator\Model\Projection;
use Esdm\Generator\Model\Query;
use Esdm\Generator\Model\ReadModel;
use Esdm\Generator\Model\Scenario;
use Esdm\Generator\Model\Schema;
use Esdm\Generator\Rules\AggregateRules;
use Esdm\Generator\Rules\Boundaries as BoundaryRules;
use Esdm\Generator\Rules\Policies;
use Esdm\Generator\Rules\ValueRules;
use Esdm\Generator\Rules\Wiring;
use Esdm\Generator\Support\Str;
use App\Shared\Values\Values;

/**
 * Emits a runnable, dockerized Symfony application that implements the ESDM model with CQRS and
 * event sourcing: commands -> pure decider -> events appended to the event store (subject
 * `/<aggregate>/<id>`, nimbus-compatible data envelope). Read side: the worker role follows the
 * store's one global order and projects into MongoDB (`rm_*`). The event store is the seam: the
 * same app on EventSourcingDB or on PostgreSQL (1001 M1).
 */
class SymfonyAdapter implements Adapter
{
    /** The read store's database: one name across the family, so operators and tools find it. */
    public const READ_DATABASE = 'app';

    /** CPUs of every app container; the api serves with as many HTTP threads. */
    public const APP_CPUS = 2;

    private string $namespace = 'App';
    private ?Model $model = null;

    public function __construct(private readonly StoreSeam $seam)
    {
    }

    public function name(): string
    {
        return $this->seam->name();
    }

    public function description(): string
    {
        return $this->seam->description();
    }

    public function slug(): string
    {
        return $this->seam->slug();
    }

    public function generate(Model $model, array $options): GeneratedProject
    {
        $namespace = (string) ($options['namespace'] ?? 'App');
        $appName = (string) ($options['appName'] ?? $model->domain);
        $source = (string) ($options['source'] ?? 'https://esdm-extensions.io/' . $model->domain);

        $project = new GeneratedProject();
        $this->namespace = $namespace;
        $this->model = $model;

        foreach ($model->boundedContexts as $context) {
            foreach ($context->aggregates as $aggregate) {
                $this->emitEventTypes($project, $namespace, $context, $aggregate);
                $this->emitState($project, $namespace, $context, $aggregate);
                $this->emitDecider($project, $namespace, $context, $aggregate);
                $this->emitCommands($project, $namespace, $context, $aggregate);
                $this->emitApplicationService($project, $namespace, $context, $aggregate);
            }
            foreach ($context->readModels as $readModel) {
                $this->emitProjector($project, $namespace, $context, $readModel);
            }
            if ($context->aggregates !== [] || $context->readModels !== []) {
                $this->emitController($project, $namespace, $context);
            }
            QuerySpec::emit($project, $namespace, $context);
        }
        // the read side ports belong to every app (1001 M13, M14), with read models or not yet
        Runtime::add($project, $namespace, 'Shared/Feel');
        Runtime::add($project, $namespace, 'Shared/Values');
        Runtime::add($project, $namespace, 'Shared/Query');
        Runtime::add($project, $namespace, 'Shared/Rows');
        Runtime::add($project, $namespace, 'Shared/Command');
        Runtime::add($project, $namespace, 'Shared/Http');
        Runtime::add($project, $namespace, 'Shared/EventStore');
        Runtime::add($project, $namespace, 'Shared/Values');
        // the store's own EventStore, EventStream and StoreConnection, under one name on both stores
        Runtime::add($project, $namespace, $this->seam->runtimeDirectory(), 'Shared/EventStore');
        Runtime::add($project, $namespace, 'Shared/Subscription');
        Runtime::add($project, $namespace, 'Shared/Process');
        Runtime::add($project, $namespace, 'Shared/Ops');
        $this->emitEventSchema($project, $namespace, $model);

        Boundaries::emit($project, $namespace, $model);
        $this->emitPolicies($project, $namespace, $model);
        $handlers = ExternalSpec::emit($project, $namespace, $model);
        $managers = Processes::emit($project, $namespace, $model);
        $this->emitObserveWorker($project, $namespace, $model, $handlers);
        $this->emitWorker($project, $namespace, $model, $managers, $handlers);
        $this->emitCommandRouter($project, $namespace, $model);
        $this->emitReadTables($project, $namespace, $model);
        $this->emitTests($project, $namespace, $model);
        $this->emitDevEndpoint($project, $namespace, $model, $options);
        $this->emitSkeleton($project, $namespace, $appName, $model, $source);
        Modules::emit($project, $this->seam, $model, $this->subscriptionEntries($model, $managers), ExternalSpec::handlerNames($model));

        return $project;
    }

    // ---- Domain: event-type constants ---------------------------------------

    private function emitEventTypes(GeneratedProject $project, string $ns, BoundedContext $context, Aggregate $aggregate): void
    {
        $ctx = Str::studly($context->name);
        $class = Str::studly($aggregate->name) . 'Events';

        $lines = [
            '/** Event-type constants of the `' . $aggregate->name . '` aggregate (CloudEvents `type`). */',
            'final class ' . $class,
            '{',
        ];
        foreach ($aggregate->events as $event) {
            $lines[] = '    public const ' . $this->eventConst($event) . ' = ' . $this->q($event->type) . ';';
        }
        $lines[] = '}';

        $project->add(
            'src/' . $ctx . '/Domain/Event/' . $class . '.php',
            $this->phpFile($ns . '\\' . $ctx . '\\Domain\\Event', [], $lines),
        );
    }

    // ---- Domain: state fold --------------------------------------------------

    private function emitState(GeneratedProject $project, string $ns, BoundedContext $context, Aggregate $aggregate): void
    {
        $ctx = Str::studly($context->name);
        $class = Str::studly($aggregate->name) . 'State';
        $eventsClass = Str::studly($aggregate->name) . 'Events';
        $idProp = Str::camel($aggregate->identityField);

        $lines = [
            '/**',
            ' * Pure state fold of the `' . $aggregate->name . '` aggregate: replaying a subject through',
            ' * evolve() rebuilds current state. No store knowledge lives here.',
            ' */',
            'final class ' . $class,
            '{',
        ];
        $objects = [];
        foreach ($aggregate->nonIdentityState() as $field) {
            // the status belongs to the state machine
            if ($field->name === 'status' && $aggregate->stateMachine !== null) {
                continue;
            }
            $default = Types::defaultLiteral($field);
            $open = str_contains($default, '(object)');
            $lines[] = '    public ' . Types::nullablePhpType($field) . ' $' . Str::camel($field->name) . ' = ' . ($open ? 'null' : $default) . ';';
            if ($open) {
                $objects[] = '        $this->' . Str::camel($field->name) . ' = ' . $default . ';';
            }
        }
        if ($aggregate->stateMachine !== null) {
            $lines[] = '    public ?string $status = null;';
        }
        $lines[] = '';
        $lines[] = '    public function __construct(public readonly string $' . $idProp . ')';
        $lines[] = '    {';
        array_push($lines, ...$objects);
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    /** @param array<string, mixed> $data */';
        $lines[] = '    public function evolve(string $type, array $data): void';
        $lines[] = '    {';
        $lines[] = '        switch ($type) {';
        foreach ($aggregate->events as $event) {
            $lines[] = '            case ' . $eventsClass . '::' . $this->eventConst($event) . ':';
            foreach ($this->stateAssignments($aggregate, $event) as $assign) {
                $lines[] = '                ' . $assign;
            }
            $lines[] = '                return;';
        }
        $lines[] = '        }';
        $lines[] = '    }';
        $lines[] = '}';

        $project->add(
            'src/' . $ctx . '/Domain/' . $class . '.php',
            $this->phpFile($ns . '\\' . $ctx . '\\Domain', [$ns . '\\' . $ctx . '\\Domain\\Event\\' . $eventsClass, $ns . '\\Shared\\EventStore\\Fields'], $lines),
        );
    }

    /** The `$this->x = ...;` fold assignments for one event. */
    private function stateAssignments(Aggregate $aggregate, Event $event): array
    {
        $out = [];
        foreach ($event->lifecycle === Lifecycle::Delete ? [] : $event->data as $field) {
            if ($field->name === $aggregate->identityField || !$aggregate->state->has($field->name) || ($field->name === 'status' && $aggregate->stateMachine !== null)) {
                continue;
            }
            $prop = Str::camel($field->name);
            // an absent field is not stated, so the state keeps what it has
            $absent = $event->lifecycle === Lifecycle::Create && $field->hasDefault ? Types::defaultLiteral($field) : '$this->' . $prop;
            $out[] = '$this->' . $prop . ' = Fields::value($data, ' . $this->q($prop) . ', ' . $absent . ');';
        }

        if ($aggregate->stateMachine !== null) {
            $target = $aggregate->stateMachine->transitionTarget($event->name);
            if ($target === null && $event->lifecycle === Lifecycle::Create) {
                $target = $aggregate->stateMachine->initial;
            }
            if ($target !== null) {
                $out[] = '$this->status = ' . $this->q($target) . ';';
            }
        }

        return $out;
    }

    // ---- Domain: pure decider -------------------------------------------------

    private function emitDecider(GeneratedProject $project, string $ns, BoundedContext $context, Aggregate $aggregate): void
    {
        $ctx = Str::studly($context->name);
        $class = Str::studly($aggregate->name);
        $eventsClass = $class . 'Events';
        $domainNs = $ns . '\\' . $ctx . '\\Domain';

        $uses = [
            $ns . '\\Shared\\EventStore\\DomainEvent',
            $ns . '\\Shared\\EventStore\\Fields',
            $domainNs . '\\Event\\' . $eventsClass,
        ];
        foreach ($aggregate->commands as $command) {
            $uses[] = $domainNs . '\\Command\\' . Str::studly($command->name);
        }
        $uses[] = $ns . '\\Shared\\IllegalTransition';
        foreach ($aggregate->stateMachine === null ? [] : $aggregate->commands as $command) {
            if ($this->commandGuard($aggregate, $command)['feelPhp'] !== null) {
                $uses[] = $ns . '\\Shared\\Feel\\Feel';
                $uses[] = $ns . '\\Shared\\GuardViolation';
                break;
            }
        }
        $invariants = AggregateRules::invariants($aggregate);
        if ($invariants !== []) {
            $uses[] = $ns . '\\Shared\\Feel\\Feel';
            $uses[] = $ns . '\\Shared\\InvariantViolation';
        }

        $lines = [
            '/**',
            ' * Pure decider of the `' . $aggregate->name . '` aggregate: state + command in, events out.',
            ' * Guards (state machine 0001, FEEL 0002) throw domain violations mapped to 409.',
            ' */',
            'final class ' . $class,
            '{',
        ];

        $first = true;
        foreach ($aggregate->commands as $command) {
            if (!$first) {
                $lines[] = '';
            }
            $first = false;
            $lines = array_merge($lines, $this->deciderMethod($aggregate, $command, $class, $eventsClass));
        }

        $lines[] = '';
        $lines[] = '    /** @param list<string> $from the states the command is admissible from (0001) */';
        $lines[] = '    public static function admit(string $command, ?string $status, array $from): void';
        $lines[] = '    {';
        $lines[] = '        if (!in_array($status, $from, true)) {';
        $lines[] = '            throw new IllegalTransition($command, ($status ?? \'\') === \'\' ? \'undefined\' : $status);';
        $lines[] = '        }';
        $lines[] = '    }';
        if ($invariants !== []) {
            array_push($lines, '', ...$this->invariantMethods($class . 'State', $invariants));
        }
        $lines[] = '}';

        $project->add('src/' . $ctx . '/Domain/' . $class . '.php', $this->phpFile($domainNs, $uses, $lines));
    }

    /**
     * @param list<array{name: string, node: array<string, mixed>}> $invariants
     * @return list<string>
     */
    private function invariantMethods(string $stateClass, array $invariants): array
    {
        $checks = [];
        foreach ($invariants as ['name' => $name, 'node' => $node]) {
            $checks[] = '        if (!' . Feel::predicate($node, self::stateField(...)) . ') {';
            $checks[] = '            yield ' . $this->q($name) . ';';
            $checks[] = '        }';
        }

        return [
            '    /**',
            '     * The invariants judge the state after the events; one the command may break is judged only if it held before them.',
            '     *',
            '     * @param list<DomainEvent> $events',
            '     * @param list<string> $allowed',
            '     */',
            '    private static function keepInvariants(string $command, ' . $stateClass . ' $state, array $events, array $allowed = []): void',
            '    {',
            '        $after = clone $state;',
            '        foreach ($events as $event) {',
            '            $after->evolve($event->type, $event->data);',
            '        }',
            '        $excused = $allowed === [] ? [] : array_intersect($allowed, iterator_to_array(self::broken($state), false));',
            '        foreach (self::broken($after) as $name) {',
            '            if (!in_array($name, $excused, true)) {',
            '                throw new InvariantViolation($command, null, $name);',
            '            }',
            '        }',
            '    }',
            '',
            '    /** @return \\Generator<int, string> the invariants that are not true, in the order of the model */',
            '    private static function broken(' . $stateClass . ' $state): \\Generator',
            '    {',
            ...$checks,
            '    }',
        ];
    }

    /** @return list<string> */
    private function deciderMethod(Aggregate $aggregate, Command $command, string $stateClassBase, string $eventsClass): array
    {
        $method = 'decide' . Str::studly($command->name);
        $cmdClass = Str::studly($command->name);
        $stateClass = $stateClassBase . 'State';
        $guard = $command->lifecycle === Lifecycle::Create
            ? ['state' => null, 'feelPhp' => null, 'feelText' => null]
            : $this->commandGuard($aggregate, $command);

        $params = [$stateClass . ' $state', $cmdClass . ' $command'];

        $lines = [
            '    /** @return list<DomainEvent> */',
            '    public static function ' . $method . '(' . implode(', ', $params) . '): array',
            '    {',
        ];
        $lines = array_merge($lines, $this->guardStatements($command, $guard));
        // with its last event the aggregate and its rules end
        $judged = AggregateRules::invariants($aggregate) !== [] && !BoundaryRules::deletes($aggregate, $command);
        $lines[] = '        ' . ($judged ? '$events =' : 'return') . ' [';
        foreach ($command->publishes as $name) {
            $event = $aggregate->event($name) ?? throw new \LogicException('no event ' . $name);
            $lines[] = '            new DomainEvent(' . $eventsClass . '::' . $this->eventConst($event) . ', [';
            foreach ($this->eventData($aggregate, $command, $event) as $entry) {
                $lines[] = '                ' . $entry;
            }
            $lines[] = '            ]),';
        }
        $lines[] = '        ];';
        if ($judged) {
            $allowed = $this->model === null ? [] : BoundaryRules::allowances($this->model, $aggregate, $command)['invariants'];
            $lines[] = '        self::keepInvariants(' . $this->q($command->name) . ', $state, $events' . ($allowed === [] ? '' : ', ' . Types::phpLiteral($allowed)) . ');';
            $lines[] = '';
            $lines[] = '        return $events;';
        }
        $lines[] = '    }';

        return $lines;
    }

    /** The `'key' => value,` entries of the emitted event's payload (camelCase keys). */
    private function eventData(Aggregate $aggregate, Command $command, Event $event): array
    {
        $out = [];
        $create = $command->lifecycle === Lifecycle::Create;
        $idProp = Str::camel($aggregate->identityField);
        $keys = array_column($this->boundTo($command)->keys ?? [], null, 'name');
        foreach ($event->data as $field) {
            $camel = Str::camel($field->name);
            $key = $this->q($camel);
            $given = $command->data->field($field->name);
            if (!$aggregate->free && $field->name === $aggregate->identityField) {
                $out[] = $key . ' => $state->' . $idProp . ',';
            } elseif ($given !== null && $field->hasDefault && !$given->required && !$given->hasDefault) {
                $out[] = $key . ' => Fields::value($command->data, ' . $this->q($field->name) . ', ' . Types::defaultLiteral($field) . '),';
            } elseif ($given !== null) {
                $out[] = '...Fields::stated($command->data, ' . $this->q($field->name) . ($camel === $field->name ? '' : ', ' . $key) . '),';
            } elseif ($aggregate->free && isset($keys[$field->name])) {
                $out[] = $key . ' => ' . $this->keyValue($keys[$field->name], $idProp) . ',';
            } elseif (!$create && $aggregate->state->has($field->name)) {
                // a stream of an older model may lack what the state needs today; its commands still work
                $out[] = $field->hasDefault || $field->required
                    ? $key . ' => $state->' . $camel . ' ?? ' . ($field->hasDefault ? Types::defaultLiteral($field) : Types::emptyLiteral($field)) . ','
                    : '...($state->' . $camel . ' === null ? [] : [' . $key . ' => $state->' . $camel . ']),';
            } elseif ($field->hasDefault) {
                $out[] = $key . ' => ' . Types::defaultLiteral($field) . ',';
            }
        }

        return $out;
    }

    private function boundTo(Command $command): ?Boundary
    {
        return $this->model === null ? null : BoundaryRules::boundaryOf($this->model, $command);
    }

    /** @param array{name: string, source: string, field: ?string, value: mixed, generator: ?string} $key a key of the boundary a command is bound to */
    private function keyValue(array $key, string $idProp): string
    {
        return match ($key['source']) {
            'command-payload' => '$command->data[' . $this->q((string) $key['field']) . '] ?? null',
            'static' => Types::phpLiteral($key['value']),
            default => $idProp === '' ? '$id' : '$state->' . $idProp,
        };
    }

    /**
     * A command's precondition: the states it is admissible from (0001) and an
     * optional compiled FEEL predicate (0002), bound to `$state->...`.
     *
     * @return array{state: ?list<string>, feelPhp: ?string, feelText: ?string}
     */
    private function commandGuard(Aggregate $aggregate, Command $command): array
    {
        $result = ['state' => null, 'feelPhp' => null, 'feelText' => null];
        if ($aggregate->stateMachine === null) {
            return $result;
        }
        $admit = $aggregate->stateMachine->admitFor($command->name);
        $result['state'] = $aggregate->stateMachine->admissibleFrom($command->name);
        if ($admit !== null && $admit->when !== null && $admit->when !== '') {
            $result['feelPhp'] = self::guard($admit->when, $aggregate);
            $result['feelText'] = $admit->when;
        }

        return $result;
    }

    /** A guard of the state machine (0002) as PHP over `$state`. */
    public static function guard(string $rule, Aggregate $aggregate): string
    {
        [$ast, $errors] = Feel::read($rule, Feel::stateScope($aggregate), 'predicate');
        if ($ast === null || $errors !== []) {
            throw new FeelException(sprintf('"%s": %s', $rule, implode(', ', $errors)));
        }

        return Feel::predicate($ast, self::stateField(...));
    }

    private static function stateField(string $name): string
    {
        return '$state->' . Str::camel($name);
    }

    /**
     * @param array{state: ?list<string>, feelPhp: ?string, feelText: ?string} $guard
     * @return list<string>
     */
    private function guardStatements(Command $command, array $guard): array
    {
        $lines = [];
        if ($guard['state'] !== null) {
            $list = implode(', ', array_map(fn (string $s): string => $this->q($s), $guard['state']));
            $lines[] = '        self::admit(' . $this->q($command->name) . ', $state->status, [' . $list . ']);';
            $lines[] = '';
        }
        if ($guard['feelPhp'] !== null) {
            $lines[] = '        if (!' . $guard['feelPhp'] . ') {';
            $lines[] = '            throw new GuardViolation(' . $this->q($command->name) . ', ' . $this->q((string) $guard['feelText']) . ');';
            $lines[] = '        }';
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * The errors module (1001 M4): a constructor per error code, the predicates every other module
     * asks, and the one mapping of an error to its HTTP answer, which every controller uses.
     */
    private function errorsModule(string $ns): string
    {
        $lines = [
            '/** The 1003 error envelope `{ error, message, details }` of every answer, and its codes. */',
            'final class Errors',
            '{',
            '',
            '    public static function subjectNotPristine(string $subject): SubjectNotPristine',
            '    {',
            '        return new SubjectNotPristine($subject);',
            '    }',
            '',
            '    public static function concurrencyConflict(string $command, string $subject, int $attempts): ConcurrencyViolation',
            '    {',
            '        return ConcurrencyViolation::lostRaces($command, $subject, $attempts);',
            '    }',
            '',
            '    public static function illegalTransition(string $command, ?string $from): IllegalTransition',
            '    {',
            "        return new IllegalTransition(\$command, \$from ?? 'undefined');",
            '    }',
            '',
            '    public static function guardViolation(string $command, string $requirement): GuardViolation',
            '    {',
            '        return new GuardViolation($command, $requirement);',
            '    }',
            '',
            '    public static function invalidId(): InvalidId',
            '    {',
            '        return new InvalidId();',
            '    }',
            '',
            '    public static function idTooLong(int $limit): InvalidId',
            '    {',
            "        return new InvalidId(sprintf('The id may have at most %d characters', \$limit));",
            '    }',
            '',
            '    /**',
            '     * The fields of a command that are missing or mistyped, by their paths.',
            '     *',
            '     * @param list<array{path: list<string|int>, message: string}> $issues',
            '     */',
            '    public static function invalidInput(array $issues): InvalidInput',
            '    {',
            "        \$named = array_map(static fn (array \$i): string => EventSchema::named(array_slice(\$i['path'], 1)) . ' ' . \$i['message'], \$issues);",
            '',
            "        return new InvalidInput(implode('; ', \$named), ['errorCode' => 'INVALID_INPUT', 'issues' => \$issues]);",
            '    }',
            '',
            '    /** A body that is empty or not JSON. */',
            '    public static function invalidBody(): InvalidInput',
            '    {',
            "        return new InvalidInput('The body is not JSON', ['errorCode' => 'INVALID_BODY']);",
            '    }',
            '',
            '    /** @return array{0: int, 1: array<string, mixed>} a webhook whose signature or token does not fit */',
            '    public static function unauthorized(): array',
            '    {',
            "        return [401, ['error' => 'UNAUTHORIZED', 'message' => 'bad or missing token', 'details' => ['errorCode' => 'UNAUTHORIZED']]];",
            '    }',
            '',
            '    public static function eventTooLarge(?\Throwable $previous = null): EventTooLarge',
            '    {',
            '        return new EventTooLarge($previous);',
            '    }',
            '',
            '    public static function bodyTooLarge(): BodyTooLarge',
            '    {',
            '        return new BodyTooLarge();',
            '    }',
            '',
            '    /** @return array{0: int, 1: array<string, mixed>} a path or a method the app does not have */',
            '    public static function notFound(): array',
            '    {',
            "        return [404, ['error' => 'NOT_FOUND', 'message' => 'There is nothing at this path', 'details' => ['errorCode' => 'NOT_FOUND']]];",
            '    }',
            '',
            '    /** @return array{0: int, 1: array<string, mixed>} nothing of the error goes out */',
            '    public static function unexpected(): array',
            '    {',
            "        return [500, ['error' => 'INTERNAL_SERVER_ERROR', 'message' => 'Internal server error', 'details' => ['errorCode' => 'INTERNAL_SERVER_ERROR']]];",
            '    }',
            '',
            '    public static function concurrentWrite(string $command, string $boundary, int $attempts): InvariantViolation',
            '    {',
            '        return new InvariantViolation($command, $boundary, null, $attempts);',
            '    }',
            '',
            '    /** Of an aggregate when there is no boundary. */',
            '    public static function invariantViolation(string $command, ?string $boundary, string $invariant): InvariantViolation',
            '    {',
            '        return new InvariantViolation($command, $boundary, $invariant);',
            '    }',
        ];
        array_push(
            $lines,
            '',
            '    public static function isTransient(\\Throwable $error): bool',
            '    {',
            '        return Failure::isTransient($error);',
            '    }',
            '',
            '    /** A domain refusal, the business rule saying no: final after one send (1002 section 6). */',
            '    public static function isRefusal(\\Throwable $error): bool',
            '    {',
            '        return $error instanceof DomainViolation && Failure::classify($error) === FailureKind::Refusal;',
            '    }',
            '',
            '    public static function isMisconfigured(\\Throwable $error): bool',
            '    {',
            '        return Failure::isMisconfigured($error);',
            '    }',
            '',
            '    /**',
            '     * The status and body of an error; one the family does not know says nothing of its cause.',
            '     *',
            '     * @return array{0: int, 1: array<string, mixed>}',
            '     */',
            '    public static function toHttp(\\Throwable $error): array',
            '    {',
            "        \$body = static fn (string \$code, array \$details): array => ['error' => \$code, 'message' => \$error->getMessage(), 'details' => \$details];",
            '',
            '        return match (true) {',
            "            \$error instanceof InvalidInput => [400, \$body('INVALID_INPUT', \$error->details)],",
            "            \$error instanceof BodyTooLarge, \$error instanceof EventTooLarge => [413, \$body('BODY_TOO_LARGE', ['errorCode' => 'BODY_TOO_LARGE'])],",
            '            $error instanceof BadQuery => [400, $error->body()],',
            "            \$error instanceof SchemaMismatch => [400, \$body('INVALID_INPUT', ['errorCode' => 'SCHEMA_MISMATCH'])],",
            "            \$error instanceof InvalidId => [400, \$body('INVALID_INPUT', \$error->details())],",
            "            \$error instanceof DomainViolation => [409, \$body('CONFLICT', \$error->details())],",
            '            default => self::unexpected(),',
            '        };',
            '    }',
            '}',
        );
        $uses = [
            $ns . '\\Shared\\EventStore\\EventSchema',
            $ns . '\\Shared\\EventStore\\EventTooLarge',
            $ns . '\\Shared\\EventStore\\SchemaMismatch',
            $ns . '\\Shared\\Http\\BodyTooLarge',
            $ns . '\\Shared\\Http\\InvalidInput',
            $ns . '\\Shared\\Query\\BadQuery',
            $ns . '\\Shared\\Subscription\\Failure',
            $ns . '\\Shared\\Subscription\\FailureKind',
        ];

        return $this->phpFile($ns . '\\Shared', $uses, $lines);
    }

    // ---- Domain: command DTOs -------------------------------------------------

    private function emitCommands(GeneratedProject $project, string $ns, BoundedContext $context, Aggregate $aggregate): void
    {
        $ctx = Str::studly($context->name);
        $commandNs = $ns . '\\' . $ctx . '\\Domain\\Command';

        foreach ($aggregate->commands as $command) {
            $class = Str::studly($command->name);
            $shape = [];
            foreach ($command->data as $field) {
                $type = !$aggregate->free && $field->name === $aggregate->identityField ? 'mixed' : Types::docType($field);
                $shape[] = $field->name . ($field->required || $field->hasDefault ? ': ' : '?: ') . $type;
            }

            $lines = [
                'final readonly class ' . $class,
                '{',
                '    /** @param array{' . implode(', ', $shape) . '} $data an optional field that is absent is not stated */',
                '    public function __construct(public array $data)',
                '    {',
                '    }',
                '}',
            ];

            $project->add(
                'src/' . $ctx . '/Domain/Command/' . $class . '.php',
                $this->phpFile($commandNs, [], $lines),
            );
        }
    }

    // ---- Application service ---------------------------------------------------

    private function emitApplicationService(GeneratedProject $project, string $ns, BoundedContext $context, Aggregate $aggregate): void
    {
        $ctx = Str::studly($context->name);
        $appNs = $ns . '\\' . $ctx . '\\Application';
        $domainNs = $ns . '\\' . $ctx . '\\Domain';
        $aggClass = Str::studly($aggregate->name);
        $stateClass = $aggClass . 'State';

        $uses = [
            $domainNs . '\\' . $aggClass,
            $domainNs . '\\' . $stateClass,
            $ns . '\\Shared\\EventStore\\EventStore',
        ];
        foreach ($aggregate->commands as $command) {
            $uses[] = $domainNs . '\\Command\\' . Str::studly($command->name);
        }
        $uses[] = $ns . '\\Shared\\EventStore\\StoredEvent';
        $uses[] = $ns . '\\Shared\\EventStore\\Write';
        $guarded = false;
        foreach ($aggregate->commands as $command) {
            if ($this->boundariesOf($aggregate, $command) !== []) {
                $guarded = true;
            }
        }
        if ($guarded) {
            $uses[] = $ns . '\\Shared\\Boundary\\Boundaries';
            $uses[] = $ns . '\\Shared\\EventStore\\BoundaryCondition';
        }
        $uses = array_values(array_unique($uses));

        $lines = [
            'final class ' . $aggClass . 'Service',
            '{',
            '    private const SUBJECT_ROOT = ' . $this->q($this->subjectRoot($aggregate)) . ';',
            '',
            '    private readonly Write $write;',
            '',
            '    public function __construct(' . ($guarded ? 'private readonly ' : '') . 'EventStore $eventStore)',
            '    {',
            '        $this->write = new Write($eventStore);',
            '    }',
        ];

        foreach ($aggregate->commands as $command) {
            $lines[] = '';
            $lines = array_merge($lines, $this->serviceMethod($aggregate, $command, $aggClass, $stateClass));
        }

        $lines[] = '';
        $lines[] = '    /** @param list<StoredEvent> $events */';
        $lines[] = '    private static function fold(string $id, array $events): ' . $stateClass;
        $lines[] = '    {';
        $lines[] = '        $state = new ' . $stateClass . '($id);';
        $lines[] = '        foreach ($events as $event) {';
        $lines[] = '            $state->evolve($event->type, $event->payload);';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        return $state;';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    public static function subject(string $id): string';
        $lines[] = '    {';
        $lines[] = '        return self::SUBJECT_ROOT . \'/\' . $id;';
        $lines[] = '    }';
        $lines[] = '}';

        $project->add(
            'src/' . $ctx . '/Application/' . $aggClass . 'Service.php',
            $this->phpFile($appNs, $uses, $lines),
        );
    }

    /** @return list<Boundary> */
    private function boundariesOf(Aggregate $aggregate, Command $command): array
    {
        return $this->model === null ? [] : Boundaries::forCommand($this->model, $aggregate, $command);
    }

    /** What judges the events of a command, as one condition for their append (0007 sections 4, 5 and 8). */
    private function boundaryGuard(Aggregate $aggregate, Command $command): string
    {
        $class = fn (Boundary $b): string => '\\' . Boundaries::className($this->namespace, $b) . '::class';
        $boundaries = $this->boundariesOf($aggregate, $command);
        $args = ['$this->eventStore', $this->q($command->name), '[' . implode(', ', array_map($class, $boundaries)) . ']', '$events'];
        $own = $this->boundTo($command);
        if ($own !== null && in_array($own, $boundaries, true)) {
            $keys = array_map(fn (array $key): string => $this->q($key['name']) . ' => ' . $this->keyValue($key, ''), $own->keys);
            $args[] = 'bound: [' . $class($own) . ', [' . implode(', ', $keys) . ']]';
        }
        $allowed = $this->model === null ? [] : BoundaryRules::allowances($this->model, $aggregate, $command)['boundaries'];
        if ($allowed !== []) {
            $args[] = 'allowed: ' . Types::phpLiteral($allowed);
        }

        return 'fn (array $events): ?BoundaryCondition => Boundaries::guard(' . implode(', ', $args) . ')';
    }

    /**
     * One command of the application service: the pure decider over the shared write module (1001 M2),
     * which loads, decides, appends under the subject's precondition and decides again after a lost race.
     *
     * @return list<string>
     */
    private function serviceMethod(Aggregate $aggregate, Command $command, string $aggClass, string $stateClass): array
    {
        $method = 'run' . Str::studly($command->name);
        $decider = 'decide' . Str::studly($command->name);
        $cmdClass = Str::studly($command->name);
        $boundaries = $this->boundariesOf($aggregate, $command);
        $create = $command->lifecycle === Lifecycle::Create;

        $args = ['$state', '$command'];
        $decide = 'static fn (' . $stateClass . ' $state): array => ' . $aggClass . '::' . $decider . '(' . implode(', ', $args) . ')';
        $id = '$id';
        $fold = 'static fn (array $events): ' . $stateClass . ' => self::fold(' . $id . ', $events)';
        $name = $this->q($command->name);

        $lines = [
            '    public function ' . $method . '(' . $cmdClass . ' $command, string $correlationId, ?string $causation = null): string',
            '    {',
        ];
        $given = '$command->data[' . $this->q($aggregate->identityField) . ']';
        if (!$create) {
            $lines[] = '        $id = Write::subjectId(' . $given . ' ?? null);';
        } elseif (!$aggregate->free && $command->data->has($aggregate->identityField)) {
            // an id of the caller makes the create repeatable
            $lines[] = '        $id = array_key_exists(' . $this->q($aggregate->identityField) . ', $command->data) ? Write::assertSafeId(' . $given . ') : Write::mintedId($causation);';
        } else {
            $lines[] = '        $id = Write::mintedId($causation);';
        }
        if ($boundaries !== []) {
            $lines[] = '        $this->write->mutateChecked(';
            $lines[] = '            ' . $name . ',';
            $lines[] = '            self::SUBJECT_ROOT,';
            $lines[] = '            ' . $id . ',';
            $lines[] = '            ' . $fold . ',';
            $lines[] = '            ' . $decide . ',';
            $lines[] = '            ' . $this->boundaryGuard($aggregate, $command) . ',';
            $lines[] = '            $correlationId,';
            $lines[] = '            $causation,';
            if ($create) {
                $lines[] = '            true,';
            }
            $lines[] = '        );';
        } elseif ($create) {
            $lines[] = '        $this->write->create(self::subject($id), static fn (): array => ' . $aggClass . '::' . $decider . '(new ' . $stateClass . '($id), $command), $correlationId, $causation);';
        } else {
            $lines[] = '        $this->write->mutate(' . $name . ', self::SUBJECT_ROOT, ' . $id . ', ' . $fold . ', ' . $decide . ', $correlationId, $causation);';
        }
        $lines[] = '';
        $lines[] = '        return $id;';
        $lines[] = '    }';

        return $lines;
    }

    // ---- Read model: projector ---------------------------------------------------

    private function emitProjector(GeneratedProject $project, string $ns, BoundedContext $context, ReadModel $readModel): void
    {
        $ctx = Str::studly($context->name);
        $studly = Str::studly($readModel->name);
        $collection = 'rm_' . Str::snake($readModel->name);
        $events = $this->projectedEvents($context, $readModel);
        $removes = array_filter($events, fn (Event $e): bool => !$this->insertsRow($e, $events) && $e->lifecycle === Lifecycle::Delete) !== [];

        $indexes = QuerySpec::indexes($context, $readModel);
        $index = fn (array $keys): string => '[' . Types::phpLiteral($keys) . ($keys === $indexes[0] ? ", ['unique' => true]]" : ']');
        $formerly = [];
        foreach ($readModel->columns as $column) {
            if (Str::snake($column->name) !== Str::camel($column->name)) {
                $formerly[Str::snake($column->name)] = Str::camel($column->name);
            }
        }
        // the key leads
        $columns = array_values(array_unique([Str::camel($readModel->key()), ...array_map(static fn (Field $f): string => Str::camel($f->name), $readModel->columns->fields)]));

        $lines = [
            '/** Projects events into the rows of `' . $collection . '`; an event handled again changes nothing. */',
            'final class ' . $studly . 'Projector implements EventConsumer',
            '{',
            '    private readonly ReadTable $table;',
            '',
            '    public function __construct(Database $database)',
            '    {',
            '        $this->table = self::table($database);',
            '    }',
            '',
            '    public static function table(Database $database): ReadTable',
            '    {',
            '        return new ReadTable(',
            '            $database,',
            '            name: ' . $this->q($collection) . ',',
            '            subscription: ' . $this->q(self::subscriptionId('', $readModel->name)) . ',',
            '            columns: ' . Types::phpLiteral($columns) . ',',
            '            indexes: [',
            ...array_map(static fn (array $keys): string => '                ' . $index($keys) . ',', $indexes),
            '            ],',
            '            sorted: ' . Types::phpLiteral(QuerySpec::sortCopyColumns($context, $readModel)) . ',',
            '            search: ' . QuerySpec::literal(QuerySpec::indexedSearch($context, $readModel), 3) . ',',
            '            removes: ' . ($removes ? 'true' : 'false') . ',',
            '            formerly: ' . Types::phpLiteral($formerly) . ',',
            '        );',
            '    }',
            '',
            '    public function subjectRoot(): string',
            '    {',
            '        return ' . $this->q($this->projectionSubject($context, $readModel)) . ';',
            '    }',
            '',
            '    /** @return list<string> the store types it projects; every other one is passed over */',
            '    public function types(): array',
            '    {',
            '        return [' . implode(', ', array_map(fn (Event $e): string => $this->q($e->type), $events)) . '];',
            '    }',
            '',
            '    /** The highest event id a row was projected from: where an older worker without a cursor stopped. */',
            '    public function lastPosition(): ?int',
            '    {',
            '        return Rows::lastPosition($this->table->rows());',
            '    }',
            '',
            '    /** The lane of an event: the row it writes. */',
            '    public function key' . $studly . '(StoredEvent $event): ?string',
            '    {',
            '        return match ($event->type) {',
        ];
        $byField = [];
        foreach ($events as $event) {
            $byField[$this->rowKeyField($readModel, $event)][] = $this->q($event->type);
        }
        foreach ($byField as $field => $types) {
            $lines[] = '            ' . implode(', ', $types) . ' => (string) $event->payload[' . $this->q((string) $field) . '],';
        }
        array_push(
            $lines,
            '            default => $event->subject,',
            '        };',
            '    }',
            '',
            '    public function project' . $studly . '(StoredEvent $event): void',
            '    {',
            '        $position = (int) $event->id;',
            '        switch ($event->type) {',
        );
        foreach ($events as $event) {
            $lines[] = '            case ' . $this->q($event->type) . ':';
            array_push($lines, ...$this->projectionBranch($readModel, $event, $this->insertsRow($event, $events)));
            $lines[] = '                return;';
        }
        array_push($lines, '        }', '    }', '}');

        $project->add('src/' . $ctx . '/ReadModel/' . $studly . 'Projector.php', $this->phpFile($ns . '\\' . $ctx . '\\ReadModel', [
            $ns . '\\Shared\\EventStore\\EventConsumer',
            $ns . '\\Shared\\EventStore\\Fields',
            $ns . '\\Shared\\EventStore\\StoredEvent',
            $ns . '\\Shared\\Rows\\ReadTable',
            $ns . '\\Shared\\Rows\\Rows',
            'MongoDB\\Database',
        ], $lines));
    }

    /** The field of an event that names its row: the one with the name of the row key, else the id of its aggregate. */
    private function rowKeyField(ReadModel $readModel, Event $event): string
    {
        $key = $readModel->key();

        return Str::camel($event->data->has($key) ? $key : ($this->model?->aggregate($event->boundedContext, $event->aggregate)->identityField ?? $key));
    }

    /** @return list<string> */
    private function projectionBranch(ReadModel $readModel, Event $event, bool $isAnchor): array
    {
        $key = '(string) $event->payload[' . $this->q($this->rowKeyField($readModel, $event)) . ']';
        if (!$isAnchor && $event->lifecycle === Lifecycle::Delete) {
            return ['                $this->table->delete(' . $key . ', $position);'];
        }
        $lines = [$isAnchor ? '                $this->table->insert([' : '                $this->table->update(' . $key . ', ['];
        foreach ($readModel->columns as $column) {
            $isKey = $column->name === $readModel->key();
            $name = $this->q(Str::camel($column->name));
            $field = $event->data->field($column->name);
            if (!$isAnchor) {
                if (!$isKey && $field !== null) {
                    $lines[] = '                    ...Fields::stated($event->payload, ' . $name . '),';
                }
                continue;
            }
            $lines[] = '                    ' . $name . ' => ' . match (true) {
                $isKey => $key,
                $field === null => Types::defaultLiteral($column),
                default => 'Fields::value($event->payload, ' . $name . ', ' . Types::defaultLiteral($field->hasDefault ? $field : $column) . ')',
            } . ',';
        }
        $lines[] = '                ], $position);';

        return $lines;
    }

    /** Every read model of the app: both roles make the indexes, the worker upgrades the rows. */
    private function emitReadTables(GeneratedProject $project, string $ns, Model $model): void
    {
        $tables = [];
        foreach ($model->boundedContexts as $context) {
            foreach ($context->readModels as $readModel) {
                $tables[] = '            \\' . $ns . '\\' . Str::studly($context->name) . '\\ReadModel\\' . Str::studly($readModel->name) . 'Projector::table($this->database),';
            }
        }
        $project->add('src/Shared/Rows/AppTables.php', $this->phpFile($ns . '\\Shared\\Rows', ['MongoDB\\Database'], [
            'final readonly class AppTables implements ReadTables',
            '{',
            '    public function __construct(private Database $database)',
            '    {',
            '    }',
            '',
            '    public function all(): array',
            '    {',
            '        return [',
            ...$tables,
            '        ];',
            '    }',
            '}',
        ]));
    }

    // ---- API controller -------------------------------------------------------------

    private function emitController(GeneratedProject $project, string $ns, BoundedContext $context): void
    {
        $ctx = Str::studly($context->name);
        $apiNs = $ns . '\\' . $ctx . '\\Api';
        $base = '/' . $context->name;

        $uses = [
            $ns . '\\Shared\\Command\\Commands',
            $ns . '\\Shared\\Http\\Body',
            $ns . '\\Shared\\Http\\Payload',
            $ns . '\\Shared\\Ops\\Telemetry',
            'MongoDB\\Database',
            'Symfony\\Component\\HttpFoundation\\JsonResponse',
            'Symfony\\Component\\HttpFoundation\\Request',
            'Symfony\\Component\\HttpKernel\\Attribute\\AsController',
            'Symfony\\Component\\Routing\\Attribute\\Route',
        ];

        $ctorArgs = ['        private readonly Commands $commands,'];
        $body = [];

        foreach ($context->aggregates as $aggregate) {
            foreach ($aggregate->commands as $command) {
                $body = [...$body, '', ...$this->commandAction($context, $command, $base)];
            }
        }

        $ctorArgs[] = '        private readonly Database $database,';

        foreach ($context->queries as $query) {
            $readModel = $context->readModel($query->readModel);
            if ($readModel === null) {
                continue;
            }
            // every query answers { items, total } through the engine, annotated or not (0008 section 5)
            $body = [...$body, '', ...QuerySpec::controllerAction($this->namespace, $context->name, $query)];
        }

        $uses = array_values(array_unique($uses));

        $lines = [
            '#[AsController]',
            'final class ' . $ctx . 'Controller',
            '{',
            '    public function __construct(',
        ];
        $lines = array_merge($lines, $ctorArgs);
        $lines[] = '    ) {';
        $lines[] = '    }';
        $lines = array_merge($lines, $body);
        $lines[] = '}';

        $project->add(
            'src/' . $ctx . '/Api/' . $ctx . 'Controller.php',
            $this->phpFile($apiNs, $uses, $lines),
        );
    }

    /** @return list<string> */
    private function commandAction(BoundedContext $context, Command $command, string $base): array
    {
        return [
            '    #[Route(' . $this->q($base . '/' . $command->name) . ', name: ' . $this->q($context->name . '_' . Str::snake($command->name)) . ', methods: [\'POST\'])]',
            '    public function ' . Str::controllerAction($command->name) . '(Request $request): JsonResponse',
            '    {',
            '        return new JsonResponse([\'id\' => $this->commands->route(' . $this->q(self::commandType($command)) . ', Payload::read(Body::read($request)), Telemetry::correlationId($request))]);',
            '    }',
        ];
    }

    private static function commandType(Command $command): string
    {
        return $command->domain . '.' . $command->aggregate . '.' . $command->name;
    }

    /** The one entry of every command: its input schema, then its service. */
    private function emitCommandRouter(GeneratedProject $project, string $ns, Model $model): void
    {
        $schemas = [];
        $arms = [];
        $services = [];
        foreach ($model->boundedContexts as $context) {
            $ctx = Str::studly($context->name);
            foreach ($context->aggregates as $aggregate) {
                $service = Str::camel($context->name . '-' . $aggregate->name);
                $services[] = '        private readonly \\' . $ns . '\\' . $ctx . '\\Application\\' . Str::studly($aggregate->name) . 'Service $' . $service . ',';
                foreach ($aggregate->commands as $command) {
                    $type = $this->q(self::commandType($command));
                    $schemas[] = '            ' . $type . ' => [' . self::schemaLiteral($this->inputSchema($aggregate, $command)) . ', ' . $this->door($aggregate, $command) . '],';
                    $arms[] = '                ' . $type . ' => $this->' . $service . '->run' . Str::studly($command->name)
                        . '(new \\' . $ns . '\\' . $ctx . '\\Domain\\Command\\' . Str::studly($command->name) . '($data), $correlationId, $causation),';
                }
            }
        }
        $lines = [
            'final class CommandRouter implements Commands',
            '{',
            '    public function __construct(',
            ...$services,
            '    ) {',
            '    }',
            '',
            '    public function route(string $type, Payload $payload, string $correlationId, ?string $causation = null): string',
            '    {',
            '        return Telemetry::route(Telemetry::COMMAND_ROUTER, $type, $correlationId, function () use ($type, $payload, $correlationId, $causation): string {',
            '            $data = $payload->fields(...self::input($type));',
            '',
            '            return match ($type) {',
            ...$arms,
            '            };',
            '        });',
            '    }',
            '',
            '    /** @return array{array<string, mixed>, Door} the input schema, where of an id only the presence counts, and what a sender from outside is asked beyond it */',
            '    private static function input(string $type): array',
            '    {',
            '        return match ($type) {',
            ...$schemas,
            "            default => throw new \\LogicException('no command ' . \$type),",
            '        };',
            '    }',
            '}',
        ];
        $project->add('src/Shared/Command/CommandRouter.php', $this->phpFile($ns . '\\Shared\\Command', [
            $ns . '\\Shared\\Http\\Door',
            $ns . '\\Shared\\Http\\Payload',
            $ns . '\\Shared\\Ops\\Telemetry',
        ], $lines));
    }

    private function door(Aggregate $aggregate, Command $command): string
    {
        $named = !$aggregate->free && $command->lifecycle === Lifecycle::Create && $command->data->has($aggregate->identityField);
        $args = array_filter([
            'rules' => ValueRules::of($aggregate, $command),
            'open' => ValueRules::open($aggregate, $command),
            'newId' => $named ? $aggregate->identityField : null,
        ]);
        $parts = [];
        foreach ($args as $name => $value) {
            $parts[] = $name . ': ' . Types::phpLiteral($value);
        }

        return 'new Door(' . implode(', ', $parts) . ')';
    }

    /** @return array<string, mixed> of the identity only its presence is checked: its value is judged as an id */
    private function inputSchema(Aggregate $aggregate, Command $command): array
    {
        $schema = self::schemaOf($command->data, static fn (string $name): string => $name);
        foreach ($command->data as $field) {
            if (!$aggregate->free && $field->name === $aggregate->identityField) {
                $schema['properties'][$field->name] = [];
            } elseif ($field->hasDefault) {
                $issues = [];
                $schema['properties'][$field->name]['default'] = Values::judge($field->schema, $field->default, [], $issues);
            }
        }

        return $schema;
    }

    /**
     * @param \Closure(string): string $name of a field in the stored or sent object
     * @return array<string, mixed> the JSON Schema the app checks values against
     */
    private static function schemaOf(Schema $data, \Closure $name): array
    {
        $schema = ['type' => 'object', 'properties' => [], 'required' => []];
        foreach ($data as $field) {
            $schema['properties'][$name($field->name)] = self::checked($field->schema);
            if ($field->required) {
                $schema['required'][] = $name($field->name);
            }
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed> the parts of a schema that say what a value may be
     */
    private static function checked(array $schema): array
    {
        $out = array_intersect_key($schema, ['type' => 1, 'required' => 1]) + (array_key_exists('default', $schema) ? ['default' => null] : []);
        if (!is_string($out['type'] ?? null)) {
            // a value of several types is open here; the door knows them
            return array_diff_key($out, ['type' => 1]);
        }
        if (is_array($schema['items'] ?? null)) {
            $out['items'] = self::checked($schema['items']);
        }
        if (is_array($schema['properties'] ?? null)) {
            $out['properties'] = array_map(static fn (mixed $p): array => self::checked((array) $p), $schema['properties']);
        }

        return $out;
    }

    /** @param array<string, mixed> $schema */
    private static function schemaLiteral(array $schema): string
    {
        return Types::phpLiteral(array_filter($schema, static fn (mixed $part): bool => $part !== []));
    }

    // ---- Policy -> stream consumer (event reacts, dispatches a command) -----------

    private function emitPolicies(GeneratedProject $project, string $ns, Model $model): void
    {
        foreach ($model->policies as $policy) {
            $plan = Policies::plan($policy, $model);
            $class = Str::studly($policy->name) . 'Policy';
            $types = array_map(fn (array $handled): string => $this->q($handled[1]->type), $plan['handles']);
            $sends = $targets = [];
            foreach ($plan['handles'] as $n => [$aggregate, $event]) {
                $sends[] = '            ' . $types[$n] . ' => [';
                $targets[$n] = [];
                foreach ($plan['emits'] as [$target, $command]) {
                    $sends[] = '                [' . $this->q(self::commandType($command)) . ', [';
                    foreach ($command->data as $field) {
                        $entry = self::sentField($plan['mapping'], $aggregate, $event, $field);
                        if ($entry !== null) {
                            $sends[] = '                    ' . $entry . ',';
                        }
                    }
                    $sends[] = '                ]],';
                    $identity = $target->free ? null : $command->data->field($target->identityField);
                    $value = $identity === null ? null : self::sentValue($plan['mapping'], $aggregate, $event, $identity);
                    if ($value !== null) {
                        $targets[$n][$value] = true;
                    }
                }
                $sends[] = '            ],';
            }
            $constraints = [];
            foreach ($plan['constraints'] as ['name' => $name, 'node' => $node]) {
                $constraints[] = '        if (!' . Feel::predicate($node, Mapping::field(...)) . ') {';
                $constraints[] = '            return ' . $this->q($name) . ';';
                $constraints[] = '        }';
            }
            $aggregates = array_unique(array_map(fn (array $handled): string => $this->subjectRoot($handled[0]), $plan['handles']));
            $uses = [
                $ns . '\\Shared\\Command\\Commands',
                $ns . '\\Shared\\Errors',
                $ns . '\\Shared\\EventStore\\EventConsumer',
                $ns . '\\Shared\\EventStore\\Fields',
                $ns . '\\Shared\\EventStore\\StoredEvent',
                $ns . '\\Shared\\DomainViolation',
                $ns . '\\Shared\\Http\\Payload',
                $ns . '\\Shared\\Subscription\\Causation',
                ...($plan['mapping'] !== [] || $constraints !== [] ? [$ns . '\\Shared\\Feel\\Feel'] : []),
            ];
            $names = static fn (array $items): string => implode(', ', array_map(static fn (object $item): string => $item->name, array_column($items, 1)));

            $lines = [
                '/**',
                ' * Policy `' . $policy->name . '`: ' . $names($plan['handles']) . ' sends ' . $names($plan['emits']) . ',',
                ' * as any other sender does, from a durable cursor.',
                ' */',
                'final class ' . $class . ' implements EventConsumer',
                '{',
                '    public function __construct(private readonly Commands $commands)',
                '    {',
                '    }',
                '',
                '    public function subjectRoot(): string',
                '    {',
                '        return ' . $this->q(count($aggregates) === 1 ? $aggregates[0] : '/') . ';',
                '    }',
                '',
                '    public function types(): array',
                '    {',
                '        return [' . implode(', ', $types) . '];',
                '    }',
                '',
                ...$this->policyLane($policy->name, $types, array_map(static fn (array $t): array => array_map(strval(...), array_keys($t)), $targets)),
                '',
                '    public function on' . Str::studly($policy->name) . '(StoredEvent $event): void',
                '    {',
                ...($constraints === [] ? [] : [
                    '        $broken = self::broken($event);',
                    '        if ($broken !== null) {',
                    "            fwrite(STDERR, sprintf('INFO policy " . $policy->name . " event %s skipped, %s does not hold, the reaction is done%s', \$event->id, \$broken, PHP_EOL));",
                    '',
                    '            return;',
                    '        }',
                ]),
                '        foreach (self::commands($event) as $index => [$type, $data]) {',
                // the causation makes this reaction, handed in again after a crash or a lost answer, a no-op
                '            $causation = Causation::causationId(' . $this->q(self::subscriptionId('policy', $policy->name)) . ', $event->id, $index);',
                '            try {',
                '                $this->commands->route($type, Payload::of($data), $causation, $causation);',
                '            } catch (DomainViolation $e) {',
                '                // a domain refusal is final after one send; a lost race retries, a refusal of the command itself counts',
                '                if (!Errors::isRefusal($e)) {',
                '                    throw $e;',
                '                }',
                "                fwrite(STDERR, sprintf('WARNING policy " . $policy->name . " command %s refused: %s%s', \$causation, \$e->getMessage(), PHP_EOL));",
                '            }',
                '        }',
                '    }',
                '',
                '    /** @return list<array{string, array<string, mixed>}> what the policy sends for an event, in the order of the model */',
                '    private static function commands(StoredEvent $event): array',
                '    {',
                '        return match ($event->type) {',
                ...$sends,
                '            default => [],',
                '        };',
                '    }',
                ...($constraints === [] ? [] : [
                    '',
                    '    /** The first constraint that is not true for the event. */',
                    '    private static function broken(StoredEvent $event): ?string',
                    '    {',
                    ...$constraints,
                    '',
                    '        return null;',
                    '    }',
                ]),
                '}',
            ];

            $project->add('src/' . Str::studly(self::policyContext($policy)) . '/Policy/' . $class . '.php', $this->phpFile($ns . '\\' . Str::studly(self::policyContext($policy)) . '\\Policy', $uses, $lines));
        }
    }

    /** The context a policy is filed under: the one of its first command. */
    public static function policyContext(Policy $policy): string
    {
        return $policy->emits[0]->boundedContext;
    }

    /**
     * The lane of the reaction: events that act on one aggregate are handled in store order (1002 section 9).
     *
     * @param list<string> $types
     * @param list<list<string>> $targets per type the ids its commands act on, as PHP
     * @return list<string>
     */
    private function policyLane(string $policy, array $types, array $targets): array
    {
        $head = '    public function key' . Str::studly($policy) . '(StoredEvent $event): ?string';
        if (max(array_map(count(...), $targets)) > 1) {
            return ['    /** One event acts on several aggregates, so the events are handled one after the other. */', $head, '    {', '        return ' . $this->q($policy) . ';', '    }'];
        }
        if (array_filter($targets) === []) {
            return ['    /** Every command mints its target, a subject no other event acts on: order holds per source subject. */', $head, '    {', '        return $event->subject;', '    }'];
        }
        $arms = [];
        foreach ($targets as $n => $of) {
            $arms[] = $of === [] ? '' : '            ' . $types[$n] . ' => ' . $of[0] . ',';
        }

        return [
            '    /** The aggregate the command acts on, or the source subject when the command mints its target. */',
            $head,
            '    {',
            '        $id = match ($event->type) {',
            ...array_values(array_filter($arms)),
            '            default => null,',
            '        };',
            '',
            '        return is_string($id) ? $id : $event->subject;',
            '    }',
        ];
    }

    /** @param array<string, array<string, mixed>> $mapping */
    private static function sentValue(array $mapping, Aggregate $aggregate, Event $event, Field $field): ?string
    {
        if (isset($mapping[$field->name])) {
            return Mapping::value($mapping[$field->name]);
        }
        $given = $mapping !== [] ? null : Policies::conventional($aggregate, $event, $field->name);

        return $given === null ? null : Mapping::field($given->name);
    }

    /**
     * What an event gives a field of the command: by the mapping (0005), else by the convention of names. A field that
     * gets nothing is left out, so the default of its schema applies.
     *
     * @param array<string, array<string, mixed>> $mapping
     */
    private static function sentField(array $mapping, Aggregate $aggregate, Event $event, Field $field): ?string
    {
        if (isset($mapping[$field->name])) {
            return Mapping::entry($field->name, Mapping::value($mapping[$field->name]), $field);
        }
        $given = $mapping !== [] ? null : Policies::conventional($aggregate, $event, $field->name);
        if ($given === null) {
            return null;
        }
        $name = Str::camel($given->name);

        return '...Fields::stated($event->payload, ' . var_export($name, true) . ($name === $field->name ? '' : ', ' . var_export($field->name, true)) . ')';
    }

    // ---- Worker role: one lane per subscription, under the failure rule ------------

    /**
     * The projectors and policies, each a subscription of its own lane.
     *
     * @return list<array{class: string, prop: string, short: string, id: string, item: string, policy: bool, old: string|null}>
     */
    private function consumers(string $ns, Model $model): array
    {
        $out = [];
        foreach ($model->boundedContexts as $context) {
            foreach ($context->readModels as $readModel) {
                $out[] = [
                    'class' => $ns . '\\' . Str::studly($context->name) . '\\ReadModel\\' . Str::studly($readModel->name) . 'Projector',
                    'prop' => Str::camel($readModel->name) . 'Projector',
                    'short' => Str::studly($readModel->name) . 'Projector',
                    'id' => self::subscriptionId('', $readModel->name),
                    'item' => Str::studly($readModel->name),
                    'policy' => false,
                    'old' => null,
                ];
            }
        }
        foreach ($model->policies as $policy) {
            $out[] = [
                'class' => $ns . '\\' . Str::studly(self::policyContext($policy)) . '\\Policy\\' . Str::studly($policy->name) . 'Policy',
                'prop' => Str::camel($policy->name) . 'Policy',
                'short' => Str::studly($policy->name) . 'Policy',
                'id' => self::subscriptionId('policy', $policy->name),
                'item' => Str::studly($policy->name),
                'policy' => true,
                // the id the policy's cursor had before 1001 section 4 named it
                'old' => Str::snake($policy->name),
            ];
        }

        return $out;
    }

    /**
     * Every subscription with its kind, model item and start, as `modules.json` names them.
     *
     * @param list<string> $managers
     * @return list<array{id: string, kind: string, item: string, start: string}>
     */
    private function subscriptionEntries(Model $model, array $managers): array
    {
        $entries = [];
        foreach ($model->boundedContexts as $context) {
            foreach ($context->readModels as $readModel) {
                $entries[] = ['id' => self::subscriptionId('', $readModel->name), 'kind' => 'projection', 'item' => $readModel->name, 'start' => 'beginning'];
            }
        }
        foreach ($this->consumers($this->namespace, $model) as $consumer) {
            if ($consumer['policy']) {
                $name = $this->policyNamed($model, $consumer['id']);
                $entries[] = ['id' => $consumer['id'], 'kind' => 'policy', 'item' => $name, 'start' => 'end'];
            }
        }
        foreach ($managers as $manager) {
            $entries[] = ['id' => self::subscriptionId('pm', $manager), 'kind' => 'process', 'item' => $manager, 'start' => 'end'];
        }
        foreach (ExternalSpec::handlerNames($model) as $handler) {
            $entries[] = ['id' => self::subscriptionId('handler', $handler), 'kind' => 'handler', 'item' => $handler, 'start' => 'end'];
        }
        usort($entries, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $entries;
    }

    private function policyNamed(Model $model, string $id): string
    {
        foreach ($model->policies as $policy) {
            if (self::subscriptionId('policy', $policy->name) === $id) {
                return $policy->name;
            }
        }

        throw new \LogicException('no policy for ' . $id);
    }

    /**
     * Every subscription id the worker runs, as health lists it (1001 section 4).
     *
     * @param list<string> $managers
     * @return list<string>
     */
    private function subscriptionIds(Model $model, array $managers = [], array $handlers = []): array
    {
        $ids = array_column($this->consumers($this->namespace, $model), 'id');
        foreach ($managers as $manager) {
            $ids[] = self::subscriptionId('pm', $manager);
        }
        foreach (ExternalSpec::handlerNames($model) as $handler) {
            $ids[] = self::subscriptionId('handler', $handler);
        }
        sort($ids);

        return $ids;
    }

    /**
     * The model's field types per store event type, for decoding a stored event (family rule D7).
     */
    private function emitEventSchema(GeneratedProject $project, string $ns, Model $model): void
    {
        $entries = [];
        foreach ($model->boundedContexts as $context) {
            foreach ($context->aggregates as $aggregate) {
                foreach ($aggregate->events as $event) {
                    $entries[$event->type] = '        ' . $this->q($event->type) . ' => ' . self::schemaLiteral(self::schemaOf($event->data, Str::camel(...))) . ',';
                }
            }
        }
        ksort($entries);
        $project->add('src/Shared/EventStore/EventTypes.php', $this->phpFile($ns . '\\Shared\\EventStore', [], [
            '/** The JSON Schema of every event type of the model: what a stored event must fit to be read. */',
            'final class EventTypes',
            '{',
            '    public const FIELDS = [',
            ...array_values($entries),
            '    ];',
            '}',
        ]));
    }

    /**
     * The command that runs subscriptions under the one runner: projections, policies and outbound handlers.
     *
     * @param list<string> $handlers
     */
    private function emitObserveWorker(GeneratedProject $project, string $ns, Model $model, array $handlers): void
    {
        $uses = [
            $ns . '\\Shared\\EventStore\\EventSchema',
            $ns . '\\Shared\\EventStore\\EventStore',
            $ns . '\\Shared\\EventStore\\EventStream',
            $ns . '\\Shared\\EventStore\\EventTypes',
            $ns . '\\Shared\\EventStore\\StoredEvent',
            $ns . '\\Shared\\Subscription\\Feed',
            $ns . '\\Shared\\Subscription\\MongoSubscriptions',
            $ns . '\\Shared\\Subscription\\Pool',
            $ns . '\\Shared\\Subscription\\Runner',
            $ns . '\\Shared\\Subscription\\Subscription',
            'Symfony\\Component\\Console\\Attribute\\AsCommand',
            'Symfony\\Component\\Console\\Command\\Command',
            'Symfony\\Component\\Console\\Input\\InputArgument',
            'Symfony\\Component\\Console\\Input\\InputInterface',
            'Symfony\\Component\\Console\\Output\\OutputInterface',
        ];
        $ctorArgs = [
            '        private readonly EventStore $eventStore,',
            '        private readonly EventStream $stream,',
            '        private readonly MongoSubscriptions $subscriptions,',
        ];
        $list = [];
        foreach ($this->consumers($ns, $model) as $consumer) {
            $uses[] = $consumer['class'];
            $ctorArgs[] = '        private readonly ' . $consumer['short'] . ' $' . $consumer['prop'] . ',';
            $of = '$this->' . $consumer['prop'];
            $handle = ($consumer['policy'] ? 'on' : 'project') . $consumer['item'];
            $list[] = '            new Subscription(' . $this->q($consumer['id']) . ', ' . $of . '->subjectRoot(), ' . $of . '->types(), $check, ' . $of . '->key' . $consumer['item'] . '(...), ' . $of . '->' . $handle . '(...)),';
        }
        if ($handlers !== []) {
            $uses[] = $ns . '\\Shared\\External\\ExternalCall';
        }
        foreach ($handlers as $handler) {
            $uses[] = $ns . '\\External\\' . $handler;
            $of = '$this->' . lcfirst($handler);
            $ctorArgs[] = '        private readonly ' . $handler . ' $' . lcfirst($handler) . ',';
            $list[] = '            ExternalCall::subscription(' . $of . ', $check),';
        }

        $lines = [
            '/** The subscriptions of one process of the worker role, each from its durable cursor under the failure rule. */',
            '#[AsCommand(\'app:observe\', \'Run the subscriptions (all, or the ones named).\')]',
            'final class ObserveCommand extends Command',
            '{',
            '    public function __construct(',
            ...$ctorArgs,
            '    ) {',
            '        parent::__construct();',
            '    }',
            '',
            '    protected function configure(): void',
            '    {',
            '        $this->addArgument(\'subscription\', InputArgument::IS_ARRAY, \'Subscription ids; none for all\');',
            '    }',
            '',
            '    protected function execute(InputInterface $input, OutputInterface $output): int',
            '    {',
            '        $ids = (array) $input->getArgument(\'subscription\');',
            '        $subscriptions = array_values(array_filter($this->all(), static fn (Subscription $s): bool => $ids === [] || in_array($s->id, $ids, true)));',
            '        if ($ids !== [] && count($subscriptions) !== count($ids)) {',
            '            $output->writeln(\'ERROR not every subscription named is one of this app\');',
            '',
            '            return Command::INVALID;',
            '        }',
            '        $log = static function (string $level, string $line) use ($output): void {',
            "            if (\$level !== 'debug' || getenv('LOG_LEVEL') === 'debug') {",
            '                $output->writeln(strtoupper($level) . \' \' . $line);',
            '            }',
            '        };',
            '        $runner = new Runner($subscriptions, $this->subscriptions, $log);',
            '        $runner->run(new Pool(Runner::PROCESSES, $runner->work(...), (new Feed($this->eventStore, $this->stream))->serve(...)));',
            '',
            '        return Command::SUCCESS;',
            '    }',
            '',
            '    /** @return list<Subscription> */',
            '    private function all(): array',
            '    {',
            '        $check = static fn (array $event): StoredEvent => EventSchema::decode($event, EventTypes::FIELDS);',
            '',
            '        return [',
            ...$list,
            '        ];',
            '    }',
            '}',
        ];

        $project->add('src/Shared/Console/ObserveCommand.php', $this->phpFile($ns . '\\Shared\\Console', array_values(array_unique($uses)), $lines));
    }

    /**
     * The worker role (D1): the boot probes, the stores' setup, every subscription's start position and
     * the carry-over from older ids, then a lane per subscription under one supervisor. The api role
     * runs the same probes and the event store's setup before it serves (app:boot).
     *
     * @param list<string> $managers
     * @param list<string> $handlers
     */
    private function emitWorker(GeneratedProject $project, string $ns, Model $model, array $managers, array $handlers): void
    {
        $consumers = $this->consumers($ns, $model);
        $projectors = array_values(array_filter($consumers, static fn (array $c): bool => !$c['policy']));
        $policies = array_values(array_filter($consumers, static fn (array $c): bool => $c['policy']));
        $consulted = [];
        foreach (Boundaries::all($ns, $model) as $boundary) {
            $consulted[] = '\\' . $boundary . '::TYPES';
        }

        $uses = [
            $ns . '\\Shared\\EventStore\\EventStore',
            $ns . '\\Shared\\Ops\\Boot',
            $ns . '\\Shared\\Ops\\BootRefused',
            $ns . '\\Shared\\Ops\\Heartbeat',
            $ns . '\\Shared\\Ops\\Supervisor',
            $ns . '\\Shared\\Ops\\WorkerBeat',
            $ns . '\\Shared\\Process\\Instances',
            $ns . '\\Shared\\Rows\\ReadTable',
            $ns . '\\Shared\\Rows\\ReadTables',
            $ns . '\\Shared\\Subscription\\Feed',
            $ns . '\\Shared\\Subscription\\MongoSubscriptions',
            $ns . '\\Shared\\Subscription\\StoreFailure',
            'MongoDB\\Database',
            'Symfony\\Component\\Console\\Attribute\\AsCommand',
            'Symfony\\Component\\Console\\Command\\Command',
            'Symfony\\Component\\Console\\Input\\InputInterface',
            'Symfony\\Component\\Console\\Output\\OutputInterface',
        ];
        $ctorArgs = [
            '        private readonly EventStore $eventStore,',
            '        private readonly Database $database,',
            '        private readonly MongoSubscriptions $subscriptions,',
            '        private readonly ReadTables $tables,',
        ];
        foreach ($projectors as $projector) {
            $uses[] = $projector['class'];
            $ctorArgs[] = '        private readonly ' . $projector['short'] . ' $' . $projector['prop'] . ',';
        }
        $lanes = [];
        if ($consumers !== []) {
            // one process follows the store for every projection and policy: one feed connection, one pool of lanes
            $lanes[] = '            \'subscriptions\' => [PHP_BINARY, \'bin/console\', \'app:observe\', ' . implode(', ', array_map(fn (array $c): string => $this->q($c['id']), $consumers)) . '],';
        }
        if ($handlers !== []) {
            // a provider that is slow to answer takes no process from the projections
            $ids = array_map(static fn (string $h): string => self::subscriptionId('handler', $h), ExternalSpec::handlerNames($model));
            $lanes[] = '            \'outbound\' => [PHP_BINARY, \'bin/console\', \'app:observe\', ' . implode(', ', array_map($this->q(...), $ids)) . '],';
        }
        if ($managers !== []) {
            $lanes[] = '            \'process\' => [PHP_BINARY, \'bin/console\', \'app:process-managers\'],';
        }
        $carry = [];
        foreach ($projectors as $projector) {
            $carry[] = '        $this->carryOver(' . $this->q($projector['id']) . ', $this->' . $projector['prop'] . '->lastPosition());';
        }
        foreach ($policies as $policy) {
            $carry[] = '        $this->carryOver(' . $this->q($policy['id']) . ', $this->former(\'subscription_cursors\', ' . $this->q((string) $policy['old']) . ', \'subscriptions\', \'id\'));';
        }
        foreach ($managers as $manager) {
            $carry[] = '        $this->carryOver(' . $this->q(self::subscriptionId('pm', $manager)) . ', $this->former(\'process_feed\', ' . $this->q($manager) . ', \'process_feed\', \'manager\'));';
            $carry[] = '        (new Instances($this->database, ' . $this->q($manager) . '))->setup();';
        }
        $starts = array_map(fn (array $e): string => $this->q($e['id']) . ' => ' . $this->q($e['start']), $this->subscriptionEntries($model, $managers));
        $carry[] = '        $this->subscriptions->ensure([' . implode(', ', $starts) . '], function (): ?int {';
        $carry[] = '            $head = $this->eventStore->head();';
        $carry[] = '';
        $carry[] = '            return $head < 0 ? null : $head;';
        $carry[] = '        });';
        $carry[] = '        foreach (Feed::compare($this->eventStore, $this->subscriptions->all([' . implode(', ', array_map(fn (array $e): string => $this->q($e['id']), $this->subscriptionEntries($model, $managers))) . '])) as $id => $wrong) {';
        $carry[] = '            throw StoreFailure::misconfigured($id . \': \' . $wrong);';
        $carry[] = '        }';

        $lines = [
            '#[AsCommand(\'app:worker\', \'The worker role: the subscriptions in one process, the process managers in another.\')]',
            'final class WorkerCommand extends Command',
            '{',
            '    public function __construct(',
            ...$ctorArgs,
            '    ) {',
            '        parent::__construct();',
            '    }',
            '',
            '    protected function execute(InputInterface $input, OutputInterface $output): int',
            '    {',
            '        Heartbeat::stop();',
            '        try {',
            '            $log = static fn (string $line) => $output->writeln($line);',
            '            BootCommand::probeStores($this->eventStore, $this->database, $log);',
            '            WorkerBeat::during(fn () => Boot::probe([\'readStore positions\' => $this->start(...)], $log), alive: false);',
            '            WorkerBeat::during(fn () => Boot::probe([\'readStore rows\' => fn () => $this->upgrade($log)], $log), alive: true);',
            '        } catch (BootRefused $e) {',
            '            $output->writeln($e->getMessage());',
            '',
            '            return $e->getCode();',
            '        }',
            // the lanes hold the store connections; this process only watches them
            '        $this->eventStore->close();',
            '',
            '        return (new Supervisor([',
            ...$lanes,
            '        ], static fn (string $line) => $output->writeln(\'[worker] \' . $line), chores: [',
            '            [\'the heartbeat in the read store\', WorkerBeat::EVERY_MS, WorkerBeat::store(...)],',
            '            [\'the sweep of old deletes\', ReadTable::DELETED_SWEEP_MS, $this->forgetDeletes(...)],',
            '        ]))->run();',
            '    }',
            '',
            '    /** Gives every subscription its start, before the api takes a command that one of them would miss. */',
            '    public function start(): void',
            '    {',
            ...$carry,
            '    }',
            '',
            '    /** @param \Closure(string): void $log */',
            '    public function upgrade(\Closure $log): void',
            '    {',
            '        foreach ($this->tables->all() as $table) {',
            '            $table->upgrade($log);',
            '        }',
            '    }',
            '',
            '    private function forgetDeletes(): void',
            '    {',
            '        foreach ($this->tables->all() as $table) {',
            '            $table->forgetDeletes();',
            '        }',
            '    }',
            '',
            '    /** A position an older release kept elsewhere, once: a subscription that has a document keeps its own. */',
            '    private function carryOver(string $id, ?int $position): void',
            '    {',
            '        if ($position !== null && $position >= 0 && $this->subscriptions->find($id) === null) {',
            '            $this->subscriptions->carryOver($id, $position);',
            '        }',
            '    }',
            '',
            '    private function former(string $collection, string $id, string $table, string $column): ?int',
            '    {',
            '        $doc = $this->database->selectCollection($collection)->findOne([\'_id\' => $id]);',
            '',
            '        return $doc !== null ? (int) $doc[\'position\'] : $this->eventStore->formerPosition($table, $column, $id);',
            '    }',
            '}',
        ];
        $project->add('src/Shared/Console/WorkerCommand.php', $this->phpFile($ns . '\\Shared\\Console', array_values(array_unique($uses)), $lines));

        $callLog = $model->externalSystems['catalog'] !== [];
        $boot = [
            '#[AsCommand(\'app:boot\', \'The boot probes and the event store\\\'s setup: exits non-zero on a configuration error.\')]',
            'final class BootCommand extends Command',
            '{',
            '    public function __construct(',
            '        private readonly EventStore $eventStore,',
            '        private readonly Database $database,',
            '        private readonly ReadTables $tables,',
            '    ) {',
            '        parent::__construct();',
            '    }',
            '',
            '    protected function execute(InputInterface $input, OutputInterface $output): int',
            '    {',
            '        $log = static fn (string $line) => $output->writeln($line);',
            '        try {',
            '            self::probeStores($this->eventStore, $this->database, $log);',
            '            Boot::probe([\'readStore indexes\' => function (): void {',
            '                foreach ($this->tables->all() as $table) {',
            '                    $table->ensureIndexes();',
            '                }',
            ...($callLog ? ['                Rows::ensureCollection($this->database, MongoCallLog::COLLECTION);'] : []),
            '            }], $log);',
            '        } catch (BootRefused $e) {',
            '            $output->writeln($e->getMessage());',
            '',
            '            return $e->getCode();',
            '        }',
            '',
            '        return Command::SUCCESS;',
            '    }',
            '',
            '    /**',
            '     * Every store reached with this role\'s credential, the event store with its table made: a role that',
            '     * finds its tables gone creates them, as on a fresh install.',
            '     *',
            '     * @throws BootRefused',
            '     */',
            '    public static function probeStores(EventStore $eventStore, Database $database, \\Closure $log): void',
            '    {',
            ...(isset($this->seam->environment('')['DATABASE_URL']) ? ['        Boot::needPassword(\'DATABASE_URL\');'] : []),
            '        Boot::probe([',
            '            \'eventStore\' => static function () use ($eventStore): void {',
            '                $eventStore->setup(array_keys(array_merge(' . ($consulted === [] ? '[]' : implode(', ', $consulted)) . ')));',
            '                $eventStore->probe();',
            '            },',
            // a ping needs no credential; listing the app's collections does
            '            \'readStore\' => static function () use ($database): void {',
            '                iterator_to_array($database->listCollectionNames());',
            '            },',
            '        ], $log);',
            '    }',
            '}',
        ];
        $project->add('src/Shared/Console/BootCommand.php', $this->phpFile($ns . '\\Shared\\Console', [
            $ns . '\\Shared\\EventStore\\EventStore',
            $ns . '\\Shared\\Ops\\Boot',
            $ns . '\\Shared\\Ops\\BootRefused',
            ...($callLog ? [$ns . '\\Shared\\External\\MongoCallLog', $ns . '\\Shared\\Rows\\Rows'] : []),
            $ns . '\\Shared\\Rows\\ReadTables',
            'MongoDB\\Database',
            'Symfony\\Component\\Console\\Attribute\\AsCommand',
            'Symfony\\Component\\Console\\Command\\Command',
            'Symfony\\Component\\Console\\Input\\InputInterface',
            'Symfony\\Component\\Console\\Output\\OutputInterface',
        ], $boot));
    }

    // ---- GWT scenarios -> PHPUnit decider tests ------------------------------------

    private function emitTests(GeneratedProject $project, string $ns, Model $model): void
    {
        foreach ($model->features as $feature) {
            $aggregate = $model->aggregate($feature->boundedContext, $feature->aggregate);
            if ($aggregate === null) {
                continue;
            }

            $ctx = Str::studly($feature->boundedContext);
            $testNs = $ns . '\\Tests\\' . $ctx;
            $domainNs = $ns . '\\' . $ctx . '\\Domain';
            $aggClass = Str::studly($aggregate->name);
            $class = Str::studly($feature->name) . 'Test';

            $uses = [
                $domainNs . '\\' . $aggClass,
                $domainNs . '\\' . $aggClass . 'State',
                $domainNs . '\\Event\\' . $aggClass . 'Events',
                $ns . '\\Shared\\EventStore\\DomainEvent',
                'PHPUnit\\Framework\\TestCase',
            ];
            foreach ($feature->scenarios as $scenario) {
                $command = $this->commandOf($aggregate, $scenario->commandName);
                if ($command !== null) {
                    $uses[] = $domainNs . '\\Command\\' . Str::studly($command->name);
                }
                if ($scenario->isRejection()) {
                    $uses[] = $ns . '\\Shared\\DomainViolation';
                }
            }

            $lines = [
                'final class ' . $class . ' extends TestCase',
                '{',
            ];

            $first = true;
            foreach ($feature->scenarios as $scenario) {
                $method = $this->scenarioMethod($aggregate, $scenario, $aggClass);
                if ($method === []) {
                    continue;
                }
                if (!$first) {
                    $lines[] = '';
                }
                $first = false;
                $lines = array_merge($lines, $method);
            }

            $lines[] = '}';

            $project->add(
                'tests/' . $ctx . '/' . $class . '.php',
                $this->phpFile($testNs, array_values(array_unique($uses)), $lines),
            );
        }
    }

    /** @return list<string> */
    private function scenarioMethod(Aggregate $aggregate, Scenario $scenario, string $aggClass): array
    {
        $command = $this->commandOf($aggregate, $scenario->commandName);
        $event = $command !== null ? $aggregate->event((string) $command->primaryEvent()) : null;
        if ($command === null || $event === null) {
            return [];
        }

        $eventsClass = $aggClass . 'Events';
        $stateClass = $aggClass . 'State';
        $fn = 'decide' . Str::studly($command->name);
        $id = $this->scenarioId($aggregate, $scenario, $event);

        $lines = ['    public function test' . Str::studly($scenario->name) . '(): void', '    {'];
        if ($scenario->isRejection() && $scenario->rejectionReason !== null) {
            $lines[] = '        // ' . $scenario->rejectionReason;
        }

        $lines[] = '        $state = new ' . $stateClass . '(' . $this->q($id) . ');';
        foreach ($scenario->given as $example) {
            $ev = $aggregate->event($example->event);
            if ($ev === null) {
                continue;
            }
            $lines[] = '        $state->evolve(' . $eventsClass . '::' . $this->eventConst($ev) . ', ' . $this->dataLiteral($ev, $example->data) . ');';
        }

        $callArgs = ['$state', 'new ' . Str::studly($command->name) . '(' . $this->scenarioCommand($scenario, $command, $event) . ')'];
        $call = $aggClass . '::' . $fn . '(' . implode(', ', $callArgs) . ')';

        if ($scenario->isRejection()) {
            $lines[] = '';
            $lines[] = '        $this->expectException(DomainViolation::class);';
            $lines[] = '';
            $lines[] = '        ' . $call . ';';
            $lines[] = '    }';

            return $lines;
        }

        $lines[] = '';
        $lines[] = '        $events = ' . $call . ';';
        $lines[] = '';

        // Assert only the fields the scenario declares (subset match). A real event
        // carries more than the `then` states — a state-machine status, echoed command
        // inputs — so asserting the full payload against a fabricated default fails
        // spuriously. Undeclared fields are the decider's business, not the scenario's.
        $expected = [];
        foreach ($scenario->thenEvents as $example) {
            $ev = $aggregate->event($example->event);
            if ($ev !== null) {
                $expected[] = [$ev, $example];
            }
        }
        $lines[] = '        self::assertCount(' . count($scenario->thenEvents) . ', $events);';
        foreach ($expected as $i => [$ev, $example]) {
            $lines[] = '        self::assertSame(' . $eventsClass . '::' . $this->eventConst($ev) . ', $events[' . $i . ']->type);';
            foreach ($ev->data as $field) {
                if (!array_key_exists($field->name, $example->data)) {
                    continue;
                }
                $wanted = Types::phpLiteral($example->data[$field->name]);
                $lines[] = '        self::' . (str_contains($wanted, '(object)') ? 'assertEquals(' : 'assertSame(') . $wanted
                    . ', $events[' . $i . ']->data[' . $this->q(Str::camel($field->name)) . '] ?? null);';
            }
        }
        $lines[] = '    }';

        return $lines;
    }

    /** The data of the command of a scenario: what it states, and for a create what its event must hold. */
    private function scenarioCommand(Scenario $scenario, Command $command, Event $event): string
    {
        $createSource = [];
        if ($command->lifecycle === Lifecycle::Create) {
            foreach ($scenario->thenEvents as $example) {
                if ($example->event === $event->name) {
                    $createSource = $example->data;
                    break;
                }
            }
        }

        $parts = [];
        foreach ($command->data as $field) {
            $stated = array_key_exists($field->name, $scenario->commandData) ? $scenario->commandData : $createSource;
            if (array_key_exists($field->name, $stated)) {
                $parts[] = $this->q($field->name) . ' => ' . Types::phpLiteral($stated[$field->name]);
            } elseif ($field->hasDefault) {
                $parts[] = $this->q($field->name) . ' => ' . Types::defaultLiteral($field);
            }
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /** The payload of an example event, with the fields it states (camelCase keys). */
    private function dataLiteral(Event $event, array $data): string
    {
        $parts = [];
        foreach ($event->data as $field) {
            if (array_key_exists($field->name, $data)) {
                $parts[] = $this->q(Str::camel($field->name)) . ' => ' . Types::phpLiteral($data[$field->name]);
            }
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /** The aggregate id a scenario operates on: command data, else the then/given events. */
    private function scenarioId(Aggregate $aggregate, Scenario $scenario, Event $event): string
    {
        $idField = $aggregate->identityField;
        if (isset($scenario->commandData[$idField])) {
            return (string) $scenario->commandData[$idField];
        }
        foreach ($scenario->thenEvents as $example) {
            if ($example->event === $event->name && isset($example->data[$idField])) {
                return (string) $example->data[$idField];
            }
        }
        foreach ($scenario->given as $example) {
            if (isset($example->data[$idField])) {
                return (string) $example->data[$idField];
            }
        }

        return '';
    }

    // ---- 1003 domain-console contract (dev-only surface) ----------------------------

    /** @param array<string, mixed> $options */
    private function emitDevEndpoint(GeneratedProject $project, string $ns, Model $model, array $options): void
    {
        $project->add('src/Dev/catalog.json', $this->catalogJson($model));
        $project->add('src/Dev/source.bpmn', (string) ($options['bpmnSource'] ?? ''));
        $project->add('src/Dev/DevController.php', $this->phpFile($ns . '\\Dev', [
            $ns . '\\Shared\\EventStore\\EventStore',
            'Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController',
            'Symfony\\Component\\HttpFoundation\\JsonResponse',
            'Symfony\\Component\\HttpFoundation\\Response',
            'Symfony\\Component\\Routing\\Attribute\\Route',
        ], [
            '/**',
            ' * The window onto the app for an external domain console (1003): the model catalog, the',
            ' * authoring BPMN and the raw event stream. DevConsole answers 404 unless it is on.',
            ' */',
            'final class DevController extends AbstractController',
            '{',
            '    public function __construct(private readonly EventStore $eventStore)',
            '    {',
            '    }',
            '',
            "    #[Route('/_dev/catalog', name: 'dev_catalog', methods: ['GET'])]",
            '    public function devCatalog(): JsonResponse',
            '    {',
            "        return JsonResponse::fromJsonString((string) file_get_contents(__DIR__ . '/catalog.json'));",
            '    }',
            '',
            "    #[Route('/_dev/bpmn', name: 'dev_bpmn', methods: ['GET'])]",
            '    public function devBpmn(): Response',
            '    {',
            "        return new Response((string) file_get_contents(__DIR__ . '/source.bpmn'), Response::HTTP_OK, ['Content-Type' => 'application/xml']);",
            '    }',
            '',
            "    #[Route('/_dev/events', name: 'dev_events', methods: ['GET'])]",
            '    public function devEvents(): JsonResponse',
            '    {',
            '        try {',
            '            $rows = $this->eventStore->recent(50);',
            '        } catch (\\Throwable) {',
            '            $rows = [];',
            '        }',
            '',
            '        return new JsonResponse($rows);',
            '    }',
            '}',
        ]));
    }

    // ---- Skeleton (framework + docker wiring) -----------------------------------------

    private function emitSkeleton(GeneratedProject $project, string $ns, string $appName, Model $model, string $source): void
    {
        $project->add('composer.json', $this->composerJson($appName));
        FrankenPhp::add($project, ['mongodb', 'pcntl', ...$this->seam->extensions()]);
        $project->add('bin/role', FrankenPhp::roleScript($this->seam->storeServer()));
        $project->add('bin/ops', FrankenPhp::opsScript());
        $project->add('compose.yaml', $this->composeYaml($appName));
        $project->add('compose.override.yaml', LocalStack::composeOverride($this->seam));
        $project->add('.dockerignore', "vendor/\nvar/\n.env*\ncompose*.yaml\n");
        $project->add('Makefile', $this->makefile());
        $project->add('bin/console', $this->binConsole($appName));
        $project->add('public/index.php', $this->publicIndex($appName));
        $project->add('src/Kernel.php', $this->kernel());
        $project->add('src/Shared/Errors.php', $this->errorsModule($ns));
        $project->add('src/Shared/DomainViolation.php', $this->phpFile($ns . '\\Shared', [], [
            '/** Base for domain-rule violations (state machine + guards). Mapped to HTTP 409. */',
            'abstract class DomainViolation extends \\RuntimeException',
            '{',
            '    abstract public function errorCode(): string;',
            '',
            '    /** @return array<string, string> */',
            '    public function details(): array',
            '    {',
            '        return [\'errorCode\' => $this->errorCode()];',
            '    }',
            '}',
        ]));
        $project->add('src/Shared/IllegalTransition.php', $this->phpFile($ns . '\\Shared', [], [
            '/** A command was issued from a state the aggregate does not admit it from (0001). */',
            'final class IllegalTransition extends DomainViolation',
            '{',
            '    public function __construct(public readonly string $command, public readonly string $state)',
            '    {',
            "        parent::__construct(sprintf('%s is not allowed while \"%s\"', \$command, \$state));",
            '    }',
            '',
            "    public function errorCode(): string",
            '    {',
            "        return 'ILLEGAL_TRANSITION';",
            '    }',
            '',
            '    /** @return array<string, string> */',
            '    public function details(): array',
            '    {',
            "        return ['errorCode' => \$this->errorCode(), 'command' => \$this->command];",
            '    }',
            '}',
        ]));
        $project->add('src/Shared/GuardViolation.php', $this->phpFile($ns . '\\Shared', [], [
            '/** A command precondition (FEEL guard) was not met (0002). */',
            'final class GuardViolation extends DomainViolation',
            '{',
            '    public function __construct(public readonly string $command, public readonly string $requirement)',
            '    {',
            "        parent::__construct(sprintf('%s requires: %s', \$command, \$requirement));",
            '    }',
            '',
            "    public function errorCode(): string",
            '    {',
            "        return 'GUARD_VIOLATION';",
            '    }',
            '',
            '    /** @return array<string, string> */',
            '    public function details(): array',
            '    {',
            "        return ['errorCode' => \$this->errorCode(), 'command' => \$this->command];",
            '    }',
            '}',
        ]));
        $project->add('src/Shared/MalformedSubject.php', $this->phpFile($ns . '\\Shared', [], [
            '/** The store refuses the subject itself (an id it cannot hold), so no aggregate lives there. */',
            'final class MalformedSubject extends DomainViolation',
            '{',
            '    public function __construct(public readonly string $subject, ?\\Throwable $previous = null)',
            '    {',
            "        parent::__construct(sprintf('the store refuses the subject \"%s\"', \$subject), 0, \$previous);",
            '    }',
            '',
            "    public function errorCode(): string",
            '    {',
            "        return 'ILLEGAL_TRANSITION';",
            '    }',
            '}',
        ]));
        $project->add('src/Shared/InvalidId.php', $this->phpFile($ns . '\\Shared', [], [
            '/** A caller-assigned id both stores cannot address: the input is refused before any write. */',
            'final class InvalidId extends DomainViolation',
            '{',
            "    public function __construct(string \$message = 'The id may only hold ASCII letters, digits, underscore and hyphen')",
            '    {',
            '        parent::__construct($message);',
            '    }',
            '',
            "    public function errorCode(): string",
            '    {',
            "        return 'INVALID_ID';",
            '    }',
            '}',
        ]));
        $project->add('src/Shared/InvariantViolation.php', Boundaries::invariantViolation($ns));
        $project->add('src/Shared/ConcurrencyViolation.php', $this->phpFile($ns . '\\Shared', [], ConcurrencySpec::concurrencyViolation()));
        $project->add('src/Shared/SubjectNotPristine.php', $this->phpFile($ns . '\\Shared', [], ConcurrencySpec::subjectNotPristine()));
        $project->add('src/Shared/Mongo/MongoFactory.php', $this->mongoFactory());
        $project->add('config/bundles.php', $this->bundles());
        $project->add('config/packages/framework.yaml', $this->frameworkYaml());
        $project->add('config/routes.yaml', $this->routesYaml());
        $project->add('config/services.yaml', $this->servicesYaml($source));
        $project->add('phpunit.xml.dist', $this->phpunitXml());
        $project->add('README.md', $this->appReadme($appName));
    }

    private function composerJson(string $appName): string
    {
        $name = preg_replace('/[^a-z0-9-]+/', '-', strtolower($appName)) ?? 'app';
        $require = [
            'php' => '>=8.2',
            'ext-curl' => '*',
            'ext-mongodb' => '*',
            'mongodb/mongodb' => '^2.0',
            'nyholm/psr7' => '^1.8',
            'open-telemetry/api' => '^1.13',
            'open-telemetry/exporter-otlp' => '^1.6',
            'open-telemetry/sdk' => '^1.18',
            'symfony/console' => '^7.0',
            'symfony/framework-bundle' => '^7.0',
            'symfony/http-client' => '^7.0',
            'symfony/runtime' => '^7.4',
            'symfony/uid' => '^7.0',
            'symfony/yaml' => '^7.0',
            ...$this->seam->packages(),
        ];
        ksort($require);
        $composer = [
            'name' => 'esdm2symfony/' . $name . '-' . $this->seam->slug() . '-app',
            'description' => 'Generated by esdm2symfony (' . $this->seam->name() . ' target). Do not edit by hand; regenerate from the ESDM model.',
            'type' => 'project',
            'require' => $require,
            'require-dev' => ['phpunit/phpunit' => '^11.0'],
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
            'config' => ['allow-plugins' => ['php-http/discovery' => true, 'symfony/runtime' => true, 'tbachert/spi' => true], 'sort-packages' => true],
        ];

        return json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * The stack: the event store, mongo (read models, cursors, statuses, process instances), and one
     * image in two roles (D1): api serves HTTP, worker runs every subscription. Each role restarts.
     */
    private function composeYaml(string $appName): string
    {
        $name = preg_replace('/[^a-z0-9-]+/', '-', strtolower($appName)) ?? 'app';
        $store = $this->seam->serviceName();
        $secretName = $this->seam->secret()['name'];
        $secret = '${' . $secretName . ':-}';
        $env = '';
        foreach (['APP_ENV' => 'prod', 'APP_DEBUG' => '"0"', ...$this->seam->environment($secret), 'MONGO_URL' => 'mongodb://readstore:27017', 'MONGO_DB' => self::READ_DATABASE, 'APP_CPUS' => (string) self::APP_CPUS] as $key => $value) {
            $env .= '      ' . $key . ': ' . (str_starts_with($value, '"') ? $value : '"' . $value . '"') . "\n";
        }
        foreach (($this->model === null ? [] : Wiring::plan($this->model)['env']) as $setting) {
            $env .= '      ' . $setting . ': "${' . $setting . ":-}\"\n";
        }
        $depends = "      " . $store . ":\n        condition: service_healthy\n      readstore:\n        condition: service_healthy\n";
        // both roles name one tag, so the second build is the first one's cache and both run the same digest
        $image = '${COMPOSE_PROJECT_NAME:-' . $name . '}-app';
        // the same CPU and memory budget for every app container of the family
        $limits = '    cpus: "' . self::APP_CPUS . "\"\n    mem_limit: 1g\n    # both end by themselves within 9 s\n    stop_grace_period: 15s\n";

        return "# Generated stack: " . $store . " (the event store), readstore (MongoDB: read models, cursors, statuses, process instances), api and worker: one image in two roles.\n"
            . "# To deploy: `docker compose -f compose.yaml up -d` with " . $secretName . " in the environment or in a file .env.\n"
            . "# It publishes the api only. MongoDB has no login: whoever is in this compose network can read and write it.\n"
            . "services:\n"
            . rtrim($this->seam->composeService($secret), "\n")
            . "\n    # compose starts nothing without this variable; a plain \${NAME:?} would stop the local stack too\n    secrets: [eventstore]\n\n"
            . <<<'YAML'
              readstore:
                image: mongo:7
                volumes:
                  - mongo-data:/data/db
                restart: unless-stopped
                healthcheck:
                  test: ["CMD", "mongosh", "--quiet", "--eval", "db.adminCommand('ping').ok"]
                  # every second while it starts, every 30 s once it answers (Docker Engine 25 or later)
                  interval: 30s
                  timeout: 5s
                  retries: 3
                  start_period: 120s
                  start_interval: 1s

            YAML
            . "  api:\n    build: .\n    image: " . $image . "\n" . $limits . "    environment:\n      APP_ROLE: api\n" . $env
            . "    # a first start of a process manager begins at the store's end, so the api serves once the worker holds its positions\n"
            . "    depends_on:\n" . $depends . "      worker:\n        condition: service_healthy\n"
            . "    healthcheck:\n      test: [\"CMD\", \"curl\", \"-fsS\", \"-o\", \"/dev/null\", \"http://127.0.0.1:8000/health\"]\n"
            . "      # every second while it starts, every 30 s once it answers (Docker Engine 25 or later)\n"
            . "      interval: 30s\n      timeout: 5s\n      retries: 3\n      start_period: 120s\n      start_interval: 1s\n"
            . "    ports:\n      - \"8080:8000\"\n    restart: unless-stopped\n\n"
            . "  worker:\n    build: .\n    image: " . $image . "\n" . $limits . "    environment:\n      APP_ROLE: worker\n" . $env
            . "    depends_on:\n" . $depends
            . "    # alive while it runs its lanes; a halt never fails it\n"
            . "    healthcheck:\n      test: [\"CMD\", \"ops\", \"status\", \"--alive\"]\n"
            . "      # every second while it starts, every 30 s once it runs (Docker Engine 25 or later)\n"
            . "      interval: 30s\n      timeout: 5s\n      retries: 3\n      start_period: 120s\n      start_interval: 1s\n"
            . "    restart: unless-stopped\n\n"
            . "volumes:\n  " . $this->seam->volume() . ":\n  mongo-data:\n\n"
            . "secrets:\n  eventstore:\n    environment: " . $secretName . "\n";
    }

    private function makefile(): string
    {
        return <<<'MAKE'
        .PHONY: up down logs api-logs worker-logs

        up:
        	docker compose up -d --build

        down:
        	docker compose down -v --remove-orphans

        logs:
        	docker compose logs -f

        api-logs:
        	docker compose logs -f api

        worker-logs:
        	docker compose logs -f worker

        MAKE;
    }

    private function binConsole(string $appName): string
    {
        return str_replace('__APP__', var_export($appName, true), <<<'PHP'
        #!/usr/bin/env php
        <?php

        use App\Kernel;
        use App\Shared\Ops\Telemetry;
        use Symfony\Bundle\FrameworkBundle\Console\Application;

        // the settings are in the environment of the container only
        $_SERVER['APP_RUNTIME_OPTIONS'] = ['disable_dotenv' => true];
        require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';

        return static function (array $context): Application {
            Telemetry::start(__APP__);
            $kernel = new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);

            return new Application($kernel);
        };

        PHP);
    }

    private function publicIndex(string $appName): string
    {
        return str_replace('__APP__', var_export($appName, true), <<<'PHP'
        <?php

        use App\Kernel;
        use App\Shared\Ops\Telemetry;

        // the settings are in the environment of the container only
        $_SERVER['APP_RUNTIME_OPTIONS'] = ['disable_dotenv' => true];
        require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';

        return static function (array $context): Kernel {
            Telemetry::start(__APP__);

            return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
        };

        PHP);
    }

    private function kernel(): string
    {
        return <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App;

        use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
        use Symfony\Component\HttpKernel\Kernel as BaseKernel;

        final class Kernel extends BaseKernel
        {
            use MicroKernelTrait;
        }

        PHP;
    }

    private function mongoFactory(): string
    {
        return <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App\Shared\Mongo;

        use MongoDB\Client;
        use MongoDB\Database;

        /** Builds the read-model database; plain arrays keep the row shape explicit. */
        final class MongoFactory
        {
            /** Each process has one connection and no pool, so the wait for a server is the wait for a connection. */
            public const BOUNDS = ['serverSelectionTimeoutMS' => 5_000, 'serverSelectionTryOnce' => false, 'connectTimeoutMS' => 10_000, 'socketTimeoutMS' => 10_000];

            public function __construct(
                private readonly string $url,
                private readonly string $database,
            ) {
            }

            public function create(): Database
            {
                return (new Client($this->url, self::BOUNDS))->selectDatabase($this->database, [
                    'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
                ]);
            }
        }

        PHP;
    }

    private function bundles(): string
    {
        return <<<'PHP'
        <?php

        return [
            Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
        ];

        PHP;
    }

    private function frameworkYaml(): string
    {
        return <<<'YAML'
        framework:
            http_method_override: false
            handle_all_throwables: true
            php_errors:
                log: true
            router:
                utf8: true

        YAML;
    }

    private function routesYaml(): string
    {
        return <<<'YAML'
        controllers:
            resource: ../src/
            type: attribute

        YAML;
    }

    /** @return list<string> the names of the compiled process managers */
    private static function managers(Model $model): array
    {
        return array_values(array_map(static fn (ProcessManager $pm): string => $pm->name, array_filter($model->processManagers, static fn (ProcessManager $pm): bool => $pm->feel)));
    }

    private function servicesYaml(string $source): string
    {
        $sourceYaml = "'" . str_replace("'", "''", $source) . "'";
        $model = $this->model ?? throw new \LogicException('no model');
        // every subscription health lists: projections, policies, handlers and the process managers' feeds
        $handlers = '';
        foreach ($this->subscriptionIds($model, self::managers($model)) as $id) {
            $handlers .= '                - ' . $id . "\n";
        }
        $managers = '';
        foreach (self::managers($model) as $name) {
            $managers .= "                - '" . str_replace("'", "''", $name) . "'\n";
        }

        return "# Generated wiring: the event store (" . $this->seam->serviceName() . ") and MongoDB (the read side).\n"
            . <<<'YAML'
            services:
                _defaults:
                    autowire: true
                    autoconfigure: true
                    public: false

                App\:
                    resource: '../src/'
                    exclude:
                        - '../src/Kernel.php'
                        - '../src/*/Domain/'
                        - '../src/Shared/EventStore/DomainEvent.php'
                        - '../src/Shared/EventStore/StoredEvent.php'
                        - '../src/Shared/EventStore/BoundaryCondition.php'

            YAML
            . $this->seam->connectionService()
            . "    App\\Shared\\EventStore\\EventStore:\n        arguments:\n            \$source: " . $sourceYaml . "\n\n"
            . "    App\\Shared\\Ops\\Readiness:\n        arguments:\n            \$subscriptions:\n" . ($handlers === '' ? "                []\n" : $handlers) . "\n"
            . "    App\\Shared\\Ops\\StatusBoard:\n        arguments:\n            \$subscriptions:\n" . ($handlers === '' ? "                []\n" : $handlers) . "            \$managers:\n" . ($managers === '' ? "                []\n" : $managers) . "\n"
            . <<<'YAML'
                App\Shared\Mongo\MongoFactory:
                    arguments: ['%env(MONGO_URL)%', '%env(MONGO_DB)%']

                MongoDB\Database:
                    factory: ['@App\Shared\Mongo\MongoFactory', 'create']

                App\Shared\Ops\HealthController:
                    arguments:
                        $readStoreUrl: '%env(MONGO_URL)%'
                        $readStoreName: '%env(MONGO_DB)%'

            YAML;
    }

    private function phpunitXml(): string
    {
        return <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                 xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
                 bootstrap="vendor/autoload.php"
                 colors="true"
                 failOnWarning="true">
            <testsuites>
                <testsuite name="domain">
                    <directory>tests</directory>
                </testsuite>
            </testsuites>
        </phpunit>

        XML;
    }

    private function appReadme(string $appName): string
    {
        $target = $this->seam->name();
        $store = $this->seam->runtimeDirectory() === 'Stores/Esdb' ? 'EventSourcingDB' : 'PostgreSQL';
        $deploy = LocalStack::deployReadme($this->seam);

        return <<<MD
        # {$appName} (generated)

        This application was generated by **esdm2symfony** with the `{$target}` target:
        Symfony 7 with **{$store}** as the event store and **MongoDB** for the read side.
        Do not edit it by hand; change the ESDM model and regenerate.

        ## Architecture

        One image runs in two roles (`APP_ROLE`):

        - **api**: HTTP `POST /<context>/<command>` builds a command, the application
          service replays the subject (`/<aggregate>/<id>`), folds state, runs the pure
          decider and appends the events with a write precondition: a create on an
          existing subject or a mutate on an unknown one is a 409, never a lost update.
          `GET /<context>/<query>` reads MongoDB; reads are eventually consistent.
        - **worker**: one lane per subscription (`<read-model>_1`, `policy_<p>_1`,
          `pm_<m>_1`, `handler_<h>_1`), each from a durable cursor in the `subscriptions`
          collection. A failing event is retried; a failure that repeats halts the lane on
          it, which a restart never clears.

        `GET /health` and `ops status` show every halt. Repair with `ops retry <id>`,
        `ops skip <id> <event>`, `ops retry-instance pm_<m>_1 <instance>` or
        `ops skip-instance pm_<m>_1 <instance>` (`docker compose exec worker ops ...`).
        `ops skip` passes over exactly that event and no other one.

        Run one worker. Several on the same stores are correct, a row, a command and a timer
        take effect once, but each of them may make an outbound call, with the same
        `Idempotency-Key`.

        **Restore a backup** of both stores of one moment, or a read store that is older than
        the event store, never one that is newer: the worker refuses to start (exit 78) when
        the event store is not the one its read store has read.

        The event `data` envelope (`{ payload, nimbusMeta: { correlationid } }`), the
        subject scheme and the CloudEvents `type` match the nimbus codegens.

        ## Run

        ```sh
        docker compose up -d --build
        curl -s -XPOST localhost:8080/<context>/<create-command> -d '{...}'
        curl -s localhost:8080/<context>/<list-query>
        curl -s 'localhost:8080/<context>/<get-query>?id=<id>'
        ```

        ## Domain console

        The local stack serves the **domain-console contract** (esdm-extensions 1003):
        `GET /_dev/catalog` (model catalog), `GET /_dev/bpmn` (authoring diagram) and
        `GET /_dev/events` (newest slice of the event stream), plus permissive CORS. Point the
        stack-agnostic **esdm-vue-reader** viewer at `http://localhost:8080`. The `/_dev/*`
        surface is a window for local work: it is there only with `DEV_CONSOLE=true`, which
        `compose.override.yaml` sets, and it answers 404 in a deployment.

        {$deploy}
        ## Extending the application

        Everything here is derived from the ESDM model. To change behavior, change the
        **model** and regenerate: commands and events for the write side, a **policy** for
        "whenever X happened, do Y", **read models** for other views of the data.

        MD;
    }

    // ---- 1003 catalog (the app's self-description for the console) -------------------

    /**
     * Derive, per aggregate-state field, value hints from the FEEL guards that
     * reference it — so a console can offer FEEL-conform inputs. A field
     * compared to today()/now() is temporal; literals it is compared to or
     * tested against (`= "x"`, `in [...]`) become suggested values.
     *
     * @return array<string, array{temporal: ?string, values: list<string>, rules: list<string>}>
     */
    private function feelFieldHints(Aggregate $aggregate): array
    {
        if ($aggregate->stateMachine === null) {
            return [];
        }

        $acc = [];
        foreach ($aggregate->stateMachine->admits as $admit) {
            if ($admit->when === null) {
                continue;
            }
            try {
                $ast = Feel::parse($admit->when);
            } catch (\Throwable) {
                continue;
            }
            $this->collectFeelHints($ast, $admit->when, $acc);
        }

        $hints = [];
        foreach ($acc as $field => $data) {
            $hints[$field] = [
                'temporal' => $data['temporal'] ?? null,
                'values' => array_values(array_unique($data['values'] ?? [])),
                'rules' => array_values(array_unique($data['rules'] ?? [])),
            ];
        }

        return $hints;
    }

    /** @param array<string, mixed> $node */
    private function collectFeelHints(array $node, string $rule, array &$acc): void
    {
        switch ($node['t'] ?? '') {
            case 'and':
            case 'or':
                $this->collectFeelHints($node['l'], $rule, $acc);
                $this->collectFeelHints($node['r'], $rule, $acc);
                break;
            case 'not':
                $this->collectFeelHints($node['e'], $rule, $acc);
                break;
            case 'bin':
                $this->recordFeelOperand($node['l'], $node['r'], $rule, $acc);
                $this->recordFeelOperand($node['r'], $node['l'], $rule, $acc);
                break;
            case 'in':
                if (($node['e']['t'] ?? '') === 'id') {
                    foreach ($node['list'] as $item) {
                        $this->addFeelLiteral($acc, $node['e']['name'], $item, $rule);
                    }
                }
                break;
        }
    }

    /**
     * @param array<string, mixed> $field the candidate identifier operand
     * @param array<string, mixed> $other the operand it is compared against
     */
    private function recordFeelOperand(array $field, array $other, string $rule, array &$acc): void
    {
        if (($field['t'] ?? '') !== 'id') {
            return;
        }
        $name = $field['name'];
        if (($other['t'] ?? '') === 'call') {
            $acc[$name]['temporal'] = $other['fn'] === 'now' ? 'datetime' : 'date';
            $acc[$name]['rules'][] = $rule;

            return;
        }
        $this->addFeelLiteral($acc, $name, $other, $rule);
    }

    /** @param array<string, mixed> $literal */
    private function addFeelLiteral(array &$acc, string $field, array $literal, string $rule): void
    {
        $value = match ($literal['t'] ?? '') {
            'str', 'num' => (string) $literal['v'],
            'bool' => $literal['v'] ? 'true' : 'false',
            default => null,
        };
        if ($value === null) {
            return;
        }
        $acc[$field]['values'][] = $value;
        $acc[$field]['rules'][] = $rule;
    }

    private function catalogJson(Model $model): string
    {
        $contexts = [];
        foreach ($model->boundedContexts as $context) {
            $base = '/' . $context->name;

            $commands = [];
            foreach ($context->aggregates as $aggregate) {
                $feelHints = $this->feelFieldHints($aggregate);
                foreach ($aggregate->commands as $command) {
                    $fields = [];
                    foreach ($command->data as $field) {
                        $fields[] = ['name' => $field->name, 'type' => $field->jsonType, 'feel' => $feelHints[$field->name] ?? null];
                    }
                    $guard = null;
                    $admit = $aggregate->stateMachine?->admitFor($command->name);
                    if ($admit !== null && ($admit->from !== [] || $admit->when !== null)) {
                        $guard = ['from' => $admit->from, 'when' => $admit->when];
                    }
                    $commands[] = [
                        'name' => $command->name,
                        'lifecycle' => $command->lifecycle->value,
                        'path' => $base . '/' . $command->name,
                        'fields' => $fields,
                        'guard' => $guard,
                    ];
                }
            }

            $queries = [];
            foreach ($context->queries as $query) {
                $readModel = $context->readModel($query->readModel);
                if ($readModel !== null) {
                    $queries[] = ['name' => $query->name, 'path' => $base . '/' . $query->name] + QuerySpec::catalogEntry($query, $readModel);
                }
            }

            $readModels = [];
            foreach ($context->readModels as $readModel) {
                $columns = [];
                foreach ($readModel->columns as $column) {
                    $columns[] = ['name' => Str::camel($column->name), 'type' => $column->jsonType, 'identity' => $column->name === $readModel->key()];
                }
                $listPath = null;
                foreach ($context->queries as $query) {
                    if ($query->readModel === $readModel->name && QuerySpec::listsAll($query, $readModel)) {
                        $listPath = $base . '/' . $query->name;
                        break;
                    }
                }

                // Attach the aggregate's state machine when this read model carries
                // a `status` column — so the console can show the lifecycle per row.
                $stateMachine = null;
                $projectedAggregate = null;
                foreach ($readModel->projections as $projection) {
                    $projectedAggregate = $model->aggregate($projection->boundedContext, $projection->aggregate);
                    if ($projectedAggregate !== null) {
                        break;
                    }
                }
                if ($projectedAggregate?->stateMachine !== null && $readModel->columns->has('status')) {
                    $machine = $projectedAggregate->stateMachine;
                    $admits = [];
                    foreach ($machine->admits as $admit) {
                        $cmd = $this->commandOf($projectedAggregate, $admit->command);
                        $admits[] = [
                            'command' => $admit->command,
                            'from' => $admit->from,
                            'when' => $admit->when,
                            'to' => $cmd !== null ? $machine->transitionTarget((string) $cmd->primaryEvent()) : null,
                        ];
                    }
                    $stateMachine = [
                        'statusColumn' => 'status',
                        'initial' => $machine->initial,
                        'states' => array_map(static fn ($s): array => ['name' => $s->name, 'final' => $s->final], $machine->states),
                        'admits' => $admits,
                    ];
                }

                $readModels[] = ['name' => $readModel->name, 'columns' => $columns, 'listPath' => $listPath, 'stateMachine' => $stateMachine];
            }

            $contexts[] = [
                'name' => $context->name,
                'commands' => $commands,
                'queries' => $queries,
                'readModels' => $readModels,
            ];
        }

        $policies = array_map(static fn (Policy $policy): string => $policy->name, $model->policies);
        sort($policies);
        $catalog = ['domain' => $model->domain, 'contexts' => $contexts, 'policies' => $policies];
        $systems = ExternalSpec::catalog($model);
        if ($systems !== []) {
            $catalog['externalSystems'] = $systems;
        }

        return (string) json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    // ---- Helpers ----------------------------------------------------------------------

    private function subjectRoot(Aggregate $aggregate): string
    {
        return '/' . $aggregate->name;
    }

    private function projectionSubject(BoundedContext $context, ReadModel $readModel): string
    {
        $aggregates = [];
        foreach ($this->projectedEvents($context, $readModel) as $event) {
            $aggregates[$event->aggregate] = true;
        }
        $names = array_keys($aggregates);

        return count($names) === 1 ? '/' . $names[0] : '/';
    }

    private function eventConst(Event $event): string
    {
        return strtoupper(Str::snake($event->name));
    }

    /** @return list<Event> what the read model names, or every event of its context when it names none */
    private function projectedEvents(BoundedContext $context, ReadModel $readModel): array
    {
        if ($readModel->projections === []) {
            return array_merge([], ...array_column($context->aggregates, 'events'));
        }

        return array_values(array_filter(array_map(
            fn (Projection $p): ?Event => $this->model?->aggregate($p->boundedContext, $p->aggregate)?->event($p->event),
            $readModel->projections,
        )));
    }

    /**
     * The first event that creates writes a whole row, and so does every free-standing one.
     *
     * @param list<Event> $events
     */
    private function insertsRow(Event $event, array $events): bool
    {
        $creates = array_values(array_filter($events, static fn (Event $e): bool => $e->lifecycle === Lifecycle::Create));

        return $event === ($creates[0] ?? $events[0])
            || ($event->lifecycle === Lifecycle::Create && $this->model?->aggregate($event->boundedContext, $event->aggregate)?->free === true);
    }

    private function commandOf(Aggregate $aggregate, string $name): ?Command
    {
        foreach ($aggregate->commands as $command) {
            if ($command->name === $name) {
                return $command;
            }
        }

        return null;
    }

    /** The subscription id of 1001 section 4: `<rm>_1`, `policy_<p>_1`, `pm_<m>_1`, `handler_<h>_1`. */
    public static function subscriptionId(string $kind, string $name): string
    {
        $snake = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name))), '_');

        return ($kind === '' ? '' : $kind . '_') . $snake . '_1';
    }

    private function q(string $value): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $value) . "'";
    }

    /**
     * @param list<string> $uses
     * @param list<string> $body
     */
    private function phpFile(string $namespace, array $uses, array $body): string
    {
        $uses = array_values(array_unique($uses));
        sort($uses);

        $lines = ['<?php', '', 'declare(strict_types=1);', '', 'namespace ' . $namespace . ';', ''];
        foreach ($uses as $use) {
            $lines[] = 'use ' . $use . ';';
        }
        if ($uses !== []) {
            $lines[] = '';
        }
        $lines = array_merge($lines, $body);

        return implode("\n", $lines) . "\n";
    }
}
