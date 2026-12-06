<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Symfony;

use Esdm\Generator\Adapter\Adapter;
use Esdm\Generator\Adapter\Common\Boundaries;
use Esdm\Generator\Adapter\Common\ConcurrencySpec;
use Esdm\Generator\Adapter\Common\ExternalSpec;
use Esdm\Generator\Adapter\Common\FrankenPhp;
use Esdm\Generator\Adapter\Common\Processes;
use Esdm\Generator\Adapter\Common\ProcessSpec;
use Esdm\Generator\Adapter\Common\QuerySpec;
use Esdm\Generator\Adapter\Common\Runtime;
use Esdm\Generator\Adapter\Common\Modules;
use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\Mapping;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\BoundedContext;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\EventExample;
use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Lifecycle;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\Query;
use Esdm\Generator\Model\ReadModel;
use Esdm\Generator\Model\Scenario;
use Esdm\Generator\Support\Str;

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

    /** @var array{outbound: array<string, array<string, mixed>>, inbound: array<string, array<string, mixed>>} */
    private array $wiring = ['outbound' => [], 'inbound' => []];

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
        $this->wiring = $options['wiring'] ?? ['outbound' => [], 'inbound' => []];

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
                $this->emitFinder($project, $namespace, $context, $readModel);
            }
            if ($context->aggregates !== [] || $context->readModels !== []) {
                $this->emitController($project, $namespace, $context);
            }
            QuerySpec::emit($project, $namespace, $context);
        }
        // the read side ports belong to every app (1001 M13, M14), with read models or not yet
        Runtime::add($project, $namespace, 'Shared/Query');
        Runtime::add($project, $namespace, 'Shared/Rows');
        Runtime::add($project, $namespace, 'Shared/Http');
        Runtime::add($project, $namespace, 'Shared/EventStore');
        // the store's own EventStore, EventStream and StoreConnection, under one name on both stores
        Runtime::add($project, $namespace, $this->seam->runtimeDirectory(), 'Shared/EventStore');
        Runtime::add($project, $namespace, 'Shared/Subscription');
        Runtime::add($project, $namespace, 'Shared/Process');
        Runtime::add($project, $namespace, 'Shared/Ops');
        $this->emitEventSchema($project, $namespace, $model);

        Boundaries::emit($project, $namespace, $model);
        $this->emitPolicies($project, $namespace, $model);
        $handlers = ExternalSpec::emit($project, $namespace, $model, $this->wiring);
        $managers = Processes::emit($project, $namespace, $model, $handlers);
        $this->emitObserveWorker($project, $namespace, $model);
        $this->emitWorker($project, $namespace, $model, $managers, $handlers);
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
        foreach ($aggregate->nonIdentityState() as $field) {
            $lines[] = '    public ' . Types::nullablePhpType($field) . ' $' . Str::camel($field->name) . ' = null;';
        }
        if ($aggregate->stateMachine !== null) {
            $lines[] = '    public ?string $status = null;';
        }
        $lines[] = '';
        $lines[] = '    public function __construct(public readonly string $' . $idProp . ')';
        $lines[] = '    {';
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
            $this->phpFile($ns . '\\' . $ctx . '\\Domain', [$ns . '\\' . $ctx . '\\Domain\\Event\\' . $eventsClass], $lines),
        );
    }

    /** The `$this->x = ...;` fold assignments for one event. */
    private function stateAssignments(Aggregate $aggregate, Event $event): array
    {
        $out = [];
        if ($event->lifecycle === Lifecycle::Create) {
            foreach ($aggregate->nonIdentityState() as $field) {
                $prop = Str::camel($field->name);
                $out[] = $event->data->has($field->name)
                    ? '$this->' . $prop . ' = ' . Types::payloadCast($field, '$data[' . $this->q($prop) . ']') . ';'
                    : '$this->' . $prop . ' = ' . Types::defaultLiteral($field) . ';';
            }
        } elseif ($event->lifecycle !== Lifecycle::Delete) {
            foreach ($event->data as $field) {
                if ($field->name === $aggregate->identityField || !$aggregate->state->has($field->name)) {
                    continue;
                }
                $prop = Str::camel($field->name);
                $out[] = '$this->' . $prop . ' = ' . Types::payloadCast($field, '$data[' . $this->q($prop) . ']') . ';';
            }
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
            $domainNs . '\\Event\\' . $eventsClass,
        ];
        foreach ($aggregate->commands as $command) {
            $uses[] = $domainNs . '\\Command\\' . Str::studly($command->name);
        }
        $uses[] = $ns . '\\Shared\\IllegalTransition';
        if ($aggregate->stateMachine !== null) {
            foreach ($aggregate->commands as $command) {
                if ($this->commandGuard($aggregate, $command)['feelPhp'] !== null) {
                    $uses[] = $ns . '\\Shared\\GuardViolation';
                    break;
                }
            }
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
            $event = $aggregate->event((string) $command->primaryEvent());
            if ($event === null) {
                continue;
            }
            if (!$first) {
                $lines[] = '';
            }
            $first = false;
            $lines = array_merge($lines, $this->deciderMethod($aggregate, $command, $event, $class, $eventsClass));
        }

        $lines[] = '';
        $lines[] = '    /** @param list<string> $from the states the command is admissible from (0001) */';
        $lines[] = '    public static function admit(string $command, ?string $status, array $from): void';
        $lines[] = '    {';
        $lines[] = '        if (!in_array($status, $from, true)) {';
        $lines[] = '            throw new IllegalTransition($command, ($status ?? \'\') === \'\' ? \'undefined\' : $status);';
        $lines[] = '        }';
        $lines[] = '    }';
        $lines[] = '}';

        $project->add('src/' . $ctx . '/Domain/' . $class . '.php', $this->phpFile($domainNs, $uses, $lines));
    }

    /** @return list<string> */
    private function deciderMethod(Aggregate $aggregate, Command $command, Event $event, string $stateClassBase, string $eventsClass): array
    {
        $method = 'decide' . Str::studly($command->name);
        $cmdClass = Str::studly($command->name);
        $stateClass = $stateClassBase . 'State';
        $guard = $command->lifecycle === Lifecycle::Create
            ? ['state' => [], 'feelPhp' => null, 'feelText' => null, 'usesToday' => false, 'usesNow' => false]
            : $this->commandGuard($aggregate, $command);

        $params = [$stateClass . ' $state', $cmdClass . ' $command'];
        foreach ($this->clockParams($guard) as $param) {
            $params[] = $param;
        }

        $lines = [
            '    /** @return list<DomainEvent> */',
            '    public static function ' . $method . '(' . implode(', ', $params) . '): array',
            '    {',
        ];
        $lines = array_merge($lines, $this->guardStatements($command, $guard));
        $lines[] = '        return [new DomainEvent(' . $eventsClass . '::' . $this->eventConst($event) . ', [';
        foreach ($this->eventData($aggregate, $command, $event) as $entry) {
            $lines[] = '            ' . $entry;
        }
        $lines[] = '        ])];';
        $lines[] = '    }';

        return $lines;
    }

    /** The `'key' => value,` entries of the emitted event's payload (camelCase keys). */
    private function eventData(Aggregate $aggregate, Command $command, Event $event): array
    {
        $out = [];
        $create = $command->lifecycle === Lifecycle::Create;
        $idProp = Str::camel($aggregate->identityField);
        foreach ($event->data as $field) {
            $key = $this->q(Str::camel($field->name));
            $camel = Str::camel($field->name);
            if ($field->name === $aggregate->identityField) {
                $out[] = $key . ' => $state->' . $idProp . ',';
            } elseif ($command->data->has($field->name)) {
                $out[] = $key . ' => $command->' . $camel . ',';
            } elseif (!$create && $aggregate->state->has($field->name)) {
                $out[] = $key . ' => $state->' . $camel . ' ?? ' . Types::defaultLiteral($field) . ',';
            } else {
                $out[] = $key . ' => ' . Types::defaultLiteral($field) . ',';
            }
        }

        return $out;
    }

    /**
     * A command's precondition: the states it is admissible from (0001) and an
     * optional compiled FEEL predicate (0002), bound to `$state->...`.
     *
     * @return array{state: list<string>, feelPhp: ?string, feelText: ?string, usesToday: bool, usesNow: bool}
     */
    private function commandGuard(Aggregate $aggregate, Command $command): array
    {
        $result = ['state' => [], 'feelPhp' => null, 'feelText' => null, 'usesToday' => false, 'usesNow' => false];
        if ($aggregate->stateMachine === null) {
            return $result;
        }
        $admit = $aggregate->stateMachine->admitFor($command->name);
        if ($admit === null) {
            return $result;
        }

        $result['state'] = $admit->from;
        if ($admit->when !== null && $admit->when !== '') {
            $compiled = Feel::compile(Feel::parse($admit->when), static fn (string $n): string => '$state->' . Str::camel($n));
            $result['feelPhp'] = $compiled['php'];
            $result['feelText'] = $admit->when;
            $result['usesToday'] = $compiled['usesToday'];
            $result['usesNow'] = $compiled['usesNow'];
        }

        return $result;
    }

    /**
     * @param array{usesToday: bool, usesNow: bool} $guard
     * @return list<string>
     */
    private function clockParams(array $guard): array
    {
        $params = [];
        if ($guard['usesToday']) {
            $params[] = 'string $today';
        }
        if ($guard['usesNow']) {
            $params[] = 'string $now';
        }

        return $params;
    }

    /**
     * @param array{state: list<string>, feelPhp: ?string, feelText: ?string} $guard
     * @return list<string>
     */
    private function guardStatements(Command $command, array $guard): array
    {
        $lines = [];
        if ($guard['state'] !== []) {
            $list = implode(', ', array_map(fn (string $s): string => $this->q($s), $guard['state']));
            $lines[] = '        self::admit(' . $this->q($command->name) . ', $state->status, [' . $list . ']);';
            $lines[] = '';
        }
        if ($guard['feelPhp'] !== null) {
            $lines[] = '        if (!(' . $guard['feelPhp'] . ')) {';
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
    private function errorsModule(string $ns, bool $boundaries): string
    {
        $lines = [
            '/** The 0004 error envelope `{ error, message, details }` of every answer, and its codes. */',
            'final class Errors',
            '{',
            "    public const REFUSAL_HEADER = 'X-Command-Refused';",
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
            '    public static function illegalTransition(string $command, string $from): IllegalTransition',
            '    {',
            '        return new IllegalTransition($command, $from);',
            '    }',
            '',
            '    public static function guardViolation(string $command, string $requirement): GuardViolation',
            '    {',
            '        return new GuardViolation($command, $requirement);',
            '    }',
            '',
            '    /** An id the store cannot hold names no aggregate: answered like an unknown one. */',
            '    public static function invalidId(string $command): IllegalTransition',
            '    {',
            "        return new IllegalTransition(\$command, 'undefined');",
            '    }',
            '',
            '    /**',
            '     * A body that is not a JSON object, or a field of the wrong type.',
            '     *',
            '     * @return array{0: int, 1: array<string, mixed>}',
            '     */',
            '    public static function invalidInput(string $command, ?string $field = null, ?string $type = null): array',
            '    {',
            '        return [400, Payload::refusal($command, $field, $type)];',
            '    }',
            '',
            '    /** An event the command decided that its readers would refuse: the input was not what the model takes. */',
            '    public static function schemaMismatch(string $command, SchemaMismatch $error): array',
            '    {',
            "        return [400, ['error' => 'INVALID_INPUT', 'message' => \$error->getMessage(), 'details' => ['errorCode' => 'SCHEMA_MISMATCH', 'command' => \$command, 'eventType' => \$error->eventType]]];",
            '    }',
        ];
        if ($boundaries) {
            array_push(
                $lines,
                '',
                '    public static function concurrentWrite(string $command, string $boundary): InvariantViolation',
                '    {',
                '        return new InvariantViolation($command, $boundary, null);',
                '    }',
                '',
                '    public static function invariantViolation(string $command, string $boundary, string $invariant): InvariantViolation',
                '    {',
                '        return new InvariantViolation($command, $boundary, $invariant);',
                '    }',
            );
        }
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
            '        return $error instanceof DomainViolation && Failure::isDomainRefusal($error);',
            '    }',
            '',
            '    public static function isMisconfigured(\\Throwable $error): bool',
            '    {',
            '        return Failure::isConfiguration($error);',
            '    }',
            '',
            '    /**',
            '     * The status, body and headers a refused command answers. A refusal of the command itself says so',
            '     * in a header, since an invalid id answers like an unknown one.',
            '     *',
            '     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>}',
            '     */',
            '    public static function toHttp(DomainViolation $error, string $command): array',
            '    {',
            "        \$headers = self::isRefusal(\$error) || Failure::isTransient(\$error) ? [] : [self::REFUSAL_HEADER => 'command'];",
            '        if ($error instanceof InvalidId) {',
            "            return [400, ['error' => 'INVALID_INPUT', 'message' => \$error->getMessage(), 'details' => \$error->details()], \$headers];",
            '        }',
            '        if ($error instanceof MalformedSubject) {',
            '            $error = self::invalidId($command);',
            '        }',
            '',
            "        return [409, ['error' => 'CONFLICT', 'message' => \$error->getMessage(), 'details' => \$error->details()], \$headers];",
            '    }',
            '}',
        );
        $uses = [
            $ns . '\\Shared\\EventStore\\SchemaMismatch',
            $ns . '\\Shared\\Http\\Payload',
            $ns . '\\Shared\\Subscription\\Failure',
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
            $params = [];
            foreach ($command->data as $field) {
                $params[] = '        public readonly ' . Types::scalarPhpType($field) . ' $' . Str::camel($field->name) . ',';
            }

            $lines = [
                'final class ' . $class,
                '{',
                '    public function __construct(',
            ];
            $lines = array_merge($lines, $params);
            $lines[] = '    ) {';
            $lines[] = '    }';
            $lines[] = '}';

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
        $idProp = Str::camel($aggregate->identityField);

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
            $uses[] = $ns . '\\Shared\\EventStore\\DomainEvent';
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
            '    public function __construct(private readonly EventStore $eventStore)',
            '    {',
            '        $this->write = new Write($eventStore);',
            '    }',
        ];

        foreach ($aggregate->commands as $command) {
            $lines[] = '';
            $lines = array_merge($lines, $this->serviceMethod($aggregate, $command, $aggClass, $stateClass, $idProp));
        }

        if ($guarded) {
            $lines[] = '';
            $lines = array_merge($lines, $this->boundaryConditionsMethod());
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

    /** @return list<string> boundary classes checking this command (0007), as `\\Fqcn::class` */
    private function boundariesOf(Aggregate $aggregate, Command $command): array
    {
        if ($this->model === null) {
            return [];
        }

        return array_map(static fn (string $c): string => '\\' . $c . '::class', Boundaries::forCommand($this->namespace, $this->model, $aggregate, $command));
    }

    /**
     * 0007 §4 and §5: read position, read the instance through the store, check the invariants, then
     * one precondition per instance that the store judges at the append.
     *
     * @return list<string>
     */
    private function boundaryConditionsMethod(): array
    {
        return explode("\n", <<<'PHP'
            /**
             * @param list<class-string> $boundaries
             * @param list<DomainEvent> $events
             * @return list<BoundaryCondition> one precondition per instance the events touch
             */
            private function boundaryConditions(string $command, array $boundaries, array $events): array
            {
                $conditions = [];
                foreach ($boundaries as $boundary) {
                    $position = $this->eventStore->position();
                    foreach (Boundaries::plan($boundary, $events) as $keys) {
                        $broken = Boundaries::check($boundary, $keys, $this->eventStore->query($boundary, $keys), $events);
                        if ($broken !== null) {
                            throw Boundaries::refuse($command, $boundary, $broken);
                        }
                        $conditions[] = new BoundaryCondition($boundary, $keys, $position);
                    }
                }

                return $conditions;
            }
        PHP);
    }

    /**
     * One command of the application service: the pure decider over the shared write module (1001 M2),
     * which loads, decides, appends under the subject's precondition and decides again after a lost race.
     *
     * @return list<string>
     */
    private function serviceMethod(Aggregate $aggregate, Command $command, string $aggClass, string $stateClass, string $idProp): array
    {
        $method = 'run' . Str::studly($command->name);
        $decider = 'decide' . Str::studly($command->name);
        $cmdClass = Str::studly($command->name);
        $boundaries = $this->boundariesOf($aggregate, $command);
        $create = $command->lifecycle === Lifecycle::Create;

        $args = ['$state', '$command'];
        if (!$create) {
            // a guard using today()/now() needs the current date/time passed in
            $guard = $this->commandGuard($aggregate, $command);
            if ($guard['usesToday']) {
                $args[] = "(new \\DateTimeImmutable())->format('Y-m-d')";
            }
            if ($guard['usesNow']) {
                $args[] = "(new \\DateTimeImmutable())->format('Y-m-d\\TH:i:sP')";
            }
        }
        $decide = 'static fn (' . $stateClass . ' $state): array => ' . $aggClass . '::' . $decider . '(' . implode(', ', $args) . ')';
        $id = $create ? '$id' : '$command->' . $idProp;
        $fold = 'static fn (array $events): ' . $stateClass . ' => self::fold(' . $id . ', $events)';
        $name = $this->q($command->name);

        $lines = [
            '    public function ' . $method . '(' . $cmdClass . ' $command, string $correlationId, ?string $causation = null): ' . ($create ? 'string' : 'void'),
            '    {',
        ];
        if ($create) {
            // a caller-assigned identity makes the create idempotent; an empty one falls back to minting
            $lines[] = '        $id = ' . ($command->data->has($aggregate->identityField)
                ? '$command->' . $idProp . " === '' ? Write::mintedId(\$causation) : \$command->" . $idProp
                : 'Write::mintedId($causation)') . ';';
            if ($command->data->has($aggregate->identityField)) {
                $lines[] = '        Write::assertCallerId($id);';
            }
        }
        if ($boundaries !== []) {
            $lines[] = '        $boundaries = [' . implode(', ', $boundaries) . '];';
            $lines[] = '        $this->write->mutateChecked(';
            $lines[] = '            ' . $name . ',';
            $lines[] = '            self::SUBJECT_ROOT,';
            $lines[] = '            ' . $id . ',';
            $lines[] = '            ' . $fold . ',';
            $lines[] = '            ' . $decide . ',';
            $lines[] = '            fn (array $events): array => $this->boundaryConditions(' . $name . ', $boundaries, $events),';
            $lines[] = '            static fn (): \\Throwable => Boundaries::refuse(' . $name . ', $boundaries[0], null),';
            $lines[] = '            $correlationId,';
            $lines[] = '            $causation,';
            if ($create) {
                $lines[] = '            true,';
            }
            $lines[] = '        );';
        } elseif ($create) {
            $lines[] = '        $this->write->create(self::subject($id), ' . $aggClass . '::' . $decider . '(new ' . $stateClass . '($id), $command), $correlationId, $causation);';
        } else {
            $lines[] = '        $this->write->mutate(' . $name . ', self::SUBJECT_ROOT, ' . $id . ', ' . $fold . ', ' . $decide . ', $correlationId, $causation);';
        }
        if ($create) {
            $lines[] = '';
            $lines[] = '        return $id;';
        }
        $lines[] = '    }';

        return $lines;
    }

    // ---- Read model: projector ---------------------------------------------------

    private function emitProjector(GeneratedProject $project, string $ns, BoundedContext $context, ReadModel $readModel): void
    {
        $ctx = Str::studly($context->name);
        $rmNs = $ns . '\\' . $ctx . '\\ReadModel';
        $class = Str::studly($readModel->name) . 'Projector';
        $collection = 'rm_' . Str::snake($readModel->name);
        $pk = $this->primaryKeyColumn($readModel);
        $events = $this->projectedEvents($context, $readModel);
        $anchor = $this->anchorEvent($events);
        $search = QuerySpec::indexedSearch($context, $readModel);
        $indexes = ['            [[' . $this->q($pk) . ' => 1], [\'unique\' => true]],'];
        foreach (array_keys(QuerySpec::indexedColumns($context, $readModel)) as $column) {
            $indexes[] = '            [[' . $this->q($column) . ' => 1]],';
        }
        if ($search !== null) {
            $indexes[] = '            [[\'_words\' => 1]],';
            $indexes[] = '            [[\'_branch\' => 1]],';
        }
        $sorted = QuerySpec::sortCopyColumns($context, $readModel);
        foreach (QuerySpec::storeOrders($context, $readModel) as $order) {
            // one index per list order, so a page is read off the index instead of sorting every row
            $keys = [];
            foreach ($order as $o) {
                $keys[$o['column']] ??= $this->q($o['column']) . ' => ' . ($o['desc'] ? '-1' : '1');
            }
            // the key alone is the unique index already
            if (array_keys($keys) !== [$pk]) {
                $indexes[] = '            [[' . implode(', ', $keys) . ']],';
            }
        }

        $uses = [
            $ns . '\\Shared\\EventStore\\EventConsumer',
            $ns . '\\Shared\\EventStore\\StoredEvent',
            'MongoDB\\Collection',
            'MongoDB\\Database',
        ];
        foreach ($this->eventsClassesOf($ns, $context, $events) as $use) {
            $uses[] = $use;
        }

        $lines = [
            '/**',
            ' * Projects events into the `' . $collection . '` MongoDB collection, in the worker role\'s lane',
            ' * of this read model; `_position` is the last event id per row, so an event handled again changes nothing.',
            ' */',
            'final class ' . $class . ' implements EventConsumer',
            '{',
            '    private const COLLECTION = ' . $this->q($collection) . ';',
            ...($search !== null ? ['    private const SEARCH = ' . QuerySpec::literal($search, 1) . ';'] : []),
            '',
            '    public function __construct(private readonly Database $database)',
            '    {',
            '    }',
            '',
            '    public function subjectRoot(): string',
            '    {',
            '        return ' . $this->q($this->projectionSubject($context, $readModel)) . ';',
            '    }',
            '',
            '    /** Indexes, and words for rows an older generator stored without them; returns those rows. */',
            '    public function setup(): int',
            '    {',
            ...($sorted !== [] ? ['        $this->sortCopiesUpgrade();'] : []),
            '        Rows::ensureIndexes($this->collection(), [',
            ...$indexes,
            '        ]);',
            ...($search !== null ? [
                '        $rows = 0;',
                '        $without = [\'$or\' => [[\'_words\' => [\'$exists\' => false]], [\'_wf\' => [\'$exists\' => false]]]];',
                '        $old = $this->collection()->find($without, [\'typeMap\' => [\'root\' => \'array\', \'document\' => \'array\', \'array\' => \'array\']]);',
                '        foreach ($old as $doc) {',
                '            // only while still without words: a projector write in between keeps its own',
                '            $done = $this->collection()->updateOne([\'_id\' => $doc[\'_id\']] + $without, [\'$set\' => self::words((array) $doc)]);',
                '            $rows += $done->getModifiedCount() ?? 0;',
                '        }',
                '        Vocabulary::reconcile($this->collection(), Vocabulary::of($this->collection()));',
                '',
                '        return $rows;',
            ] : ['', '        return 0;']),
            '    }',
            '',
            '    /** @return list<string> the store types it projects; every other one is passed over */',
            '    public function types(): array',
            '    {',
            '        return [' . implode(', ', array_map(fn (Event $e): string => Str::studly($e->aggregate) . 'Events::' . $this->eventConst($e), $events)) . '];',
            '    }',
            '',
            '    /** The highest event id a row was projected from: where an older worker without a cursor stopped. */',
            '    public function lastPosition(): ?int',
            '    {',
            '        return Rows::lastPosition($this->collection());',
            '    }',
            '',
            '    /** The lane of an event: the row it writes, which is its subject\'s. */',
            '    public function key' . Str::studly($readModel->name) . '(StoredEvent $event): ?string',
            '    {',
            '        return $event->subject;',
            '    }',
            '',
            '    public function project' . Str::studly($readModel->name) . '(StoredEvent $event): void',
            '    {',
            '        switch ($event->type) {',
        ];

        foreach ($events as $event) {
            $aggregate = $this->aggregateOf($context, $event->aggregate);
            $eventsClass = Str::studly($event->aggregate) . 'Events';
            $lines[] = '            case ' . $eventsClass . '::' . $this->eventConst($event) . ':';
            $branch = $this->projectionBranch($readModel, $event, $aggregate, $pk, $event === $anchor, $sorted);
            if ($event === $anchor) {
                // the new row's words go in with it, so no read-back follows the write
                $branch[0] = '                $doc = [';
                $branch[count($branch) - 1] = '                ];';
                $branch[] = $search !== null ? '                $this->upsert($doc + self::words($doc), (int) $event->id);' : '                $this->upsert($doc, (int) $event->id);';
            }
            $idExpr = '(string) ($event->payload[' . $this->q(Str::camel($aggregate?->identityField ?? $pk)) . "] ?? '')";
            $reindex = $search !== null && $event !== $anchor && $event->lifecycle !== Lifecycle::Delete && $this->touchesWords($event, $search);
            if ($reindex) {
                $branch[] = '                $this->index(' . $idExpr . ');';
            }
            // a write that can change the row's words: the vocabulary follows what the row then holds
            if ($search !== null && ($reindex || $event === $anchor || $event->lifecycle === Lifecycle::Delete)) {
                $branch = [
                    '                $this->withWords(' . $idExpr . ', function () use ($event): void {',
                    ...array_map(static fn (string $line): string => '    ' . $line, $branch),
                    '                });',
                ];
            }
            $lines = array_merge($lines, $branch);
            $lines[] = '                return;';
        }

        $lines[] = '        }';
        $lines[] = '    }';
        if ($sorted !== []) {
            $uses[] = $ns . '\\Shared\\Query\\Text';
            array_push(
                $lines,
                '',
                '    /** Adds the sort copies an older generator left out, for rows still without them. */',
                '    private function sortCopiesUpgrade(): void',
                '    {',
            );
            foreach ($sorted as $column) {
                $copy = $this->q('_sort_' . $column);
                array_push(
                    $lines,
                    '        foreach ($this->collection()->find([' . $copy . ' => [\'$exists\' => false]], [\'projection\' => [' . $this->q($column) . ' => 1]]) as $doc) {',
                    '            // only while still without one: a projector write in between keeps its own',
                    '            $this->collection()->updateOne([\'_id\' => $doc[\'_id\'], ' . $copy . ' => [\'$exists\' => false]], [\'$set\' => [' . $copy . ' => Text::sortCopy((string) ($doc[' . $this->q($column) . '] ?? \'\'))]]);',
                    '        }',
                );
            }
            $lines[] = '    }';
        }
        if ($search !== null) {
            $uses[] = $ns . '\\Shared\\Query\\QueryEngine';
            $uses[] = $ns . '\\Shared\\Query\\Vocabulary';
            array_push(
                $lines,
                '',
                '    /** One write of a row; the vocabulary then gains and loses words by what the row holds, read back. */',
                '    private function withWords(string $id, \\Closure $write): void',
                '    {',
                '        Vocabulary::write($this->collection(), Vocabulary::of($this->collection()), ' . $this->q($pk) . ', $id, $write);',
                '    }',
                '',
                '    /** Keeps the row\'s words next to it, for the search to filter and list its vocabulary in the store. */',
                '    private function index(string $id): void',
                '    {',
                '        $doc = $this->collection()->findOne([' . $this->q($pk) . ' => $id], [\'typeMap\' => [\'root\' => \'array\', \'document\' => \'array\', \'array\' => \'array\']]);',
                '        if ($doc === null) {',
                '            return;',
                '        }',
                '        $this->collection()->updateOne([' . $this->q($pk) . ' => $id], [\'$set\' => self::words((array) $doc)]);',
                '    }',
                '',
                '    /**',
                '     * @param array<string, mixed> $doc',
                '     * @return array{_words: list<string>, _branch: list<string>, _wf: array<string, list<string>>, _ws: array<string, list<string>>}',
                '     */',
                '    private static function words(array $doc): array',
                '    {',
                '        return QueryEngine::reindex(self::SEARCH, $doc);',
                '    }',
            );
        }
        $uses[] = $ns . '\\Shared\\Rows\\Rows';
        array_push(
            $lines,
            '',
            '    /**',
            '     * The row as the anchor event writes it, unless the row is already newer: an event handled',
            '     * again after a restart finds its own position or a later one and changes nothing.',
            '     *',
            '     * @param array<string, mixed> $doc',
            '     */',
            '    private function upsert(array $doc, int $position): void',
            '    {',
            '        Rows::upsert($this->collection(), ' . $this->q($pk) . ', $doc, $position);',
            '    }',
            '',
            '    private function collection(): Collection',
            '    {',
            '        return $this->database->selectCollection(self::COLLECTION);',
            '    }',
            '}',
        );

        $project->add('src/' . $ctx . '/ReadModel/' . $class . '.php', $this->phpFile($rmNs, $uses, $lines));
    }

    /** @param array<string, mixed> $search */
    private function touchesWords(Event $event, array $search): bool
    {
        foreach ($event->data as $field) {
            if (in_array(Str::snake($field->name), QuerySpec::wordColumns($search), true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    /** @param list<string> $sorted the columns a list orders by, each stored with its sort copy */
    private function projectionBranch(ReadModel $readModel, Event $event, ?Aggregate $aggregate, string $pk, bool $isAnchor, array $sorted = []): array
    {
        $idField = $aggregate?->identityField ?? $pk;
        $idKey = '$event->payload[' . $this->q(Str::camel($idField)) . ']';
        $idExpr = '(string) (' . $idKey . " ?? '')";

        if (!$isAnchor && $event->lifecycle === Lifecycle::Delete) {
            return ['                Rows::delete($this->collection(), ' . $this->q($pk) . ', ' . $idExpr . ', (int) $event->id);'];
        }

        if ($isAnchor) {
            $lines = [
                '                $this->collection()->insertOne([',
            ];
            foreach ($readModel->columns as $column) {
                $col = $this->q(Str::snake($column->name));
                if ($column->name === $idField) {
                    $lines[] = '                    ' . $col . ' => ' . $idExpr . ',';
                } elseif ($event->data->has($column->name)) {
                    $value = Types::payloadCast($column, '$event->payload[' . $this->q(Str::camel($column->name)) . ']');
                    $lines[] = '                    ' . $col . ' => ' . $value . ',';
                } else {
                    $value = $column->required || $column->hasDefault ? Types::defaultLiteral($column) : 'null';
                    $lines[] = '                    ' . $col . ' => ' . $value . ',';
                }
                if (in_array(Str::snake($column->name), $sorted, true)) {
                    $lines[] = '                    ' . $this->q('_sort_' . Str::snake($column->name)) . ' => Text::sortCopy((string) (' . ($column->name === $idField ? $idExpr : $value) . ')),';
                }
            }
            $lines[] = '                ]);';

            return $lines;
        }

        // mutate: update the columns the event carries (besides identity)
        // a row already past this event keeps what the later events wrote
        $lines = [
            '                Rows::update($this->collection(), ' . $this->q($pk) . ', ' . $idExpr . ', [',
        ];
        foreach ($event->data as $field) {
            if ($field->name === $idField || !$readModel->columns->has($field->name)) {
                continue;
            }
            $col = $this->q(Str::snake($field->name));
            $value = Types::payloadCast($field, '$event->payload[' . $this->q(Str::camel($field->name)) . ']');
            $lines[] = '                    ' . $col . ' => ' . $value . ',';
            if (in_array(Str::snake($field->name), $sorted, true)) {
                $lines[] = '                    ' . $this->q('_sort_' . Str::snake($field->name)) . ' => Text::sortCopy((string) (' . $value . ')),';
            }
        }
        $lines[] = '                ], (int) $event->id);';

        return $lines;
    }

    // ---- Read model: finder (query side) ------------------------------------------

    private function emitFinder(GeneratedProject $project, string $ns, BoundedContext $context, ReadModel $readModel): void
    {
        $ctx = Str::studly($context->name);
        $rmNs = $ns . '\\' . $ctx . '\\ReadModel';
        $class = Str::studly($readModel->name) . 'Finder';
        $collection = 'rm_' . Str::snake($readModel->name);
        $pk = $this->primaryKeyColumn($readModel);
        $queried = QuerySpec::queriesOf($context, $readModel) !== [];
        $search = QuerySpec::indexedSearch($context, $readModel);
        $searched = $search !== null;
        $uses = ['MongoDB\\Collection', 'MongoDB\\Database', $ns . '\\Shared\\Rows\\Rows'];
        if ($queried) {
            $uses[] = $ns . '\\Shared\\Query\\' . ($searched ? 'SlimSource' : 'RowSource');
            if ($searched) {
                $uses[] = $ns . '\\Shared\\Query\\Vocabulary';
            }
            if ($searched) {
                $uses[] = $ns . '\\Shared\\Query\\SlimCandidate';
            }
            $uses[] = $ns . '\\Shared\\Query\\StoreFilter';
            $uses[] = $ns . '\\Shared\\Query\\PageSource';
        }
        $columns = $this->q(implode(',', array_map(static fn (Field $f): string => Str::snake($f->name), $readModel->columns->fields)));

        $hydrate = [];
        $slimCasts = [];
        foreach ($readModel->columns as $column) {
            $col = Str::snake($column->name);
            $expr = '$doc[' . $this->q($col) . ']';
            $value = $column->required || $column->hasDefault || $column->isIdentity
                ? Types::payloadCast($column, $expr)
                : $expr . ' ?? null';
            $hydrate[] = '            ' . $this->q($col) . ' => ' . $value . ',';
            $slimCasts[] = '                ' . $this->q($col) . ' => ' . $value . ',';
        }

        $lines = [
            'final class ' . $class . ($queried ? ' implements ' . ($searched ? 'SlimSource' : 'RowSource') . ', PageSource' : ''),
            '{',
            '    private const COLLECTION = ' . $this->q($collection) . ';',
            '    private const COLUMNS = ' . $columns . ';',
            ...($searched ? ['    private const SEARCH_COLUMNS = ' . QuerySpec::literal(array_map(static fn (array $f): string => (string) $f['column'], $search['fields']), 1) . ';'] : []),
            '',
            '    public function __construct(private readonly Database $database)',
            '    {',
            '    }',
            '',
            '    /** @return list<array<string, mixed>> */',
            '    public function all(): array',
            '    {',
            '        return $this->rows([]);',
            '    }',
            '',
            '    /** @return list<array<string, mixed>> */',
            '    public function whereEquals(string $column, string $value): array',
            '    {',
            '        if (!in_array($column, explode(\',\', self::COLUMNS), true)) {',
            '            throw new \\InvalidArgumentException(\'not a column: \' . $column);',
            '        }',
            '',
            '        return $this->rows([$column => $value]);',
            '    }',
            ...($queried ? [
                '',
                '    /**',
                '     * @param list<array{op: string, column: string, value: mixed}> $filters',
                '     * @return list<array<string, mixed>>',
                '     */',
                '    public function matching(array $filters): array',
                '    {',
                '        $and = StoreFilter::mongo($filters, explode(\',\', self::COLUMNS));',
                '',
                '        return $this->rows($and === [] ? [] : [\'$and\' => $and]);',
                '    }',
                '',
                '    /**',
                '     * @param list<array{op: string, column: string, value: mixed}> $filters',
                '     * @param list<array{column: string, desc: bool, text: bool}> $order',
                '     * @return array{items: list<array<string, mixed>>, total: int}',
                '     */',
                '    public function page(array $filters, array $order, int $limit, int $offset): array',
                '    {',
                '        $columns = explode(\',\', self::COLUMNS);',
                '        $and = StoreFilter::mongo($filters, $columns);',
                '        $filter = $and === [] ? [] : [\'$and\' => $and];',
                '        $sort = [];',
                '        foreach ($order as $o) {',
                '            if (!in_array(str_starts_with($o[\'column\'], \'_sort_\') ? substr($o[\'column\'], 6) : $o[\'column\'], $columns, true)) {',
                '                throw new \\InvalidArgumentException(\'not a column: \' . $o[\'column\']);',
                '            }',
                '            // strings compare by their bytes, as the engine compares them',
                '            $sort[$o[\'column\']] ??= $o[\'desc\'] ? -1 : 1;',
                '        }',
                '        // one read answers the items and the total, so a row written between two reads cannot sit in only one half',
                '        $pipeline = [];',
                '        if ($filter !== []) {',
                '            $pipeline[] = [\'$match\' => $filter];',
                '        }',
                '        if ($sort !== []) {',
                '            // the order sits before the split, so the store can take it from an index',
                '            $pipeline[] = [\'$sort\' => $sort];',
                '        }',
                '        $items = [[\'$skip\' => $offset]];',
                '        if ($limit > 0) {',
                '            $items[] = [\'$limit\' => $limit];',
                '        }',
                '        $items[] = [\'$project\' => [\'_words\' => 0, \'_branch\' => 0, \'_wf\' => 0, \'_ws\' => 0]];',
                '        $pipeline[] = [\'$facet\' => [\'items\' => $items, \'total\' => [[\'$count\' => \'n\']]]];',
                '        $answer = $this->collection()->aggregate($pipeline, [\'typeMap\' => [\'root\' => \'array\', \'document\' => \'array\', \'array\' => \'array\']])->toArray()[0] ?? [];',
                '        $total = (int) (($answer[\'total\'][0][\'n\'] ?? 0));',
                '        $rows = [];',
                '        foreach ((array) ($answer[\'items\'] ?? []) as $doc) {',
                '            $rows[] = $this->hydrate((array) $doc);',
                '        }',
                '',
                '        return [\'items\' => $rows, \'total\' => $total];',
                '    }',
            ] : []),
            ...($searched ? [
                '',
                '    /** @return list<string> */',
                '    public function vocabulary(bool $branch): array',
                '    {',
                '        return $branch ? Rows::distinct($this->collection(), \'_branch\') : Vocabulary::words(Vocabulary::of($this->collection()));',
                '    }',
                '',
                '    /**',
                '     * @param list<list<string>> $any',
                '     * @param list<array{op: string, column: string, value: mixed}> $filters',
                '     * @return list<array<string, mixed>>',
                '     */',
                '    public function withWords(array $any, array $filters = []): array',
                '    {',
                '        $words = array_map(static fn (array $words): array => [\'_words\' => [\'$in\' => $words]], $any);',
                '',
                '        return $this->rows([\'$and\' => [...$words, ...StoreFilter::mongo($filters, explode(\',\', self::COLUMNS))]]);',
                '    }',
                '',
                '    /**',
                '     * @param list<string> $columns',
                '     * @param list<array{op: string, column: string, value: mixed}> $filters',
                '     * @param list<list<string>>|null $any',
                '     * @param list<string> $wanted',
                '     * @return list<array<string, mixed>>',
                '     */',
                '    public function slim(array $columns, array $filters, ?array $any, array $wanted): array',
                '    {',
                '        $known = explode(\',\', self::COLUMNS);',
                '        $projection = [\'_id\' => 0];',
                '        foreach ($columns as $column) {',
                '            if (!in_array($column, $known, true)) {',
                '                throw new \\InvalidArgumentException(\'not a column: \' . $column);',
                '            }',
                '            $projection[$column] = 1;',
                '        }',
                '        $and = StoreFilter::mongo($filters, $known);',
                '        if ($any !== null) {',
                '            foreach ($any as $words) {',
                '                $and[] = [\'_words\' => [\'$in\' => $words]];',
                '            }',
                '            // only the stored words some query word can match leave the store; the others score nothing',
                '            foreach (self::SEARCH_COLUMNS as $column) {',
                '                foreach ([\'_wf\', \'_ws\'] as $part) {',
                '                    $projection[$part . \'_\' . $column] = [\'$filter\' => [\'input\' => [\'$ifNull\' => [\'$\' . $part . \'.\' . $column, []]], \'cond\' => [\'$in\' => [\'$$this\', $wanted]]]];',
                '                }',
                '            }',
                '        }',
                '        $rows = [];',
                '        foreach ($this->collection()->find($and === [] ? [] : [\'$and\' => $and], [\'sort\' => [' . $this->q($pk) . ' => 1], \'projection\' => $projection]) as $doc) {',
                '            $doc = (array) $doc;',
                '            $words = [];',
                '            if ($any !== null) {',
                '                foreach (self::SEARCH_COLUMNS as $column) {',
                '                    $words[$column] = [array_values((array) ($doc[\'_wf_\' . $column] ?? [])), array_values((array) ($doc[\'_ws_\' . $column] ?? []))];',
                '                }',
                '            }',
                '            $rows[] = new SlimCandidate($this->hydrateSlim($doc, $columns), $words);',
                '        }',
                '',
                '        return $rows;',
                '    }',
                '',
                '    /**',
                '     * @param list<string> $keys',
                '     * @return array<string, array<string, mixed>>',
                '     */',
                '    public function byKeys(array $keys): array',
                '    {',
                '        $out = [];',
                '        foreach ($keys === [] ? [] : $this->rows([' . $this->q($pk) . ' => [\'$in\' => $keys]]) as $row) {',
                '            $out[(string) $row[' . $this->q($pk) . ']] = $row;',
                '        }',
                '',
                '        return $out;',
                '    }',
                '',
                '    /**',
                '     * @param array<string, list<array{op: string, column: string, value: mixed}>> $facets',
                '     * @return array<string, array<string, int>>',
                '     */',
                '    public function facetCounts(array $facets): array',
                '    {',
                '        $known = explode(\',\', self::COLUMNS);',
                '        $branches = [];',
                '        foreach ($facets as $column => $filters) {',
                '            if (!in_array($column, $known, true)) {',
                '                throw new \\InvalidArgumentException(\'not a column: \' . $column);',
                '            }',
                '            $and = StoreFilter::mongo($filters, $known);',
                '            $field = \'$\' . $column;',
                '            // a list counts each of its strings once per row; a value or element that is no string counts for nothing',
                '            $values = [\'$cond\' => [[\'$isArray\' => $field], [\'$setUnion\' => [[\'$filter\' => [\'input\' => $field, \'cond\' => [\'$eq\' => [[\'$type\' => \'$$this\'], \'string\']]]]]], [\'$cond\' => [[\'$eq\' => [[\'$type\' => $field], \'string\']], [$field], []]]]];',
                '            $branches[\'f\' . count($branches)] = [',
                '                [\'$match\' => $and === [] ? (object) [] : [\'$and\' => $and]],',
                '                [\'$project\' => [\'_id\' => 0, \'v\' => $values]],',
                '                [\'$unwind\' => \'$v\'],',
                '                [\'$group\' => [\'_id\' => \'$v\', \'n\' => [\'$sum\' => 1]]],',
                '            ];',
                '        }',
                '        if ($branches === []) {',
                '            return [];',
                '        }',
                '        // one pass over the rows for every facet',
                '        $all = $this->collection()->aggregate([[\'$facet\' => $branches]])->toArray()[0] ?? [];',
                '        $out = [];',
                '        foreach (array_keys($facets) as $i => $column) {',
                '            $out[$column] = [];',
                '            foreach ($all[\'f\' . $i] ?? [] as $group) {',
                '                $value = (string) ($group[\'_id\'] ?? \'\');',
                '                $out[$column][$value] = ($out[$column][$value] ?? 0) + (int) $group[\'n\'];',
                '            }',
                '        }',
                '',
                '        return $out;',
                '    }',
                '',
                '    /**',
                '     * @param list<string> $columns',
                '     * @param list<array{op: string, column: string, value: mixed}> $filters',
                '     * @param array{lat: string, lng: string} $geo',
                '     * @return array{rows: list<array<string, mixed>>, total: int}',
                '     */',
                '    public function nearest(array $columns, array $filters, array $geo, float $lat, float $lng, int $reach): array',
                '    {',
                '        $known = explode(\',\', self::COLUMNS);',
                '        $projection = [\'_id\' => 0];',
                '        foreach ([...$columns, $geo[\'lat\'], $geo[\'lng\']] as $column) {',
                '            if (!in_array($column, $known, true)) {',
                '                throw new \\InvalidArgumentException(\'not a column: \' . $column);',
                '            }',
                '        }',
                '        foreach ($columns as $column) {',
                '            $projection[$column] = 1;',
                '        }',
                '        $and = StoreFilter::mongo($filters, $known);',
                '        $phi = [\'$degreesToRadians\' => [\'$ifNull\' => [\'$\' . $geo[\'lat\'], 0]]];',
                '        $half = static fn (array $angle): array => [\'$pow\' => [[\'$sin\' => [\'$divide\' => [$angle, 2]]], 2]];',
                '        $a = [\'$add\' => [',
                '            $half([\'$subtract\' => [$phi, deg2rad($lat)]]),',
                '            [\'$multiply\' => [cos(deg2rad($lat)), [\'$cos\' => $phi], $half([\'$degreesToRadians\' => [\'$subtract\' => [[\'$ifNull\' => [\'$\' . $geo[\'lng\'], 0]], $lng]]])]],',
                '        ]];',
                '        $projection[\'_d\'] = [\'$multiply\' => [2 * 6371000.0, [\'$asin\' => [\'$sqrt\' => [\'$min\' => [1, $a]]]]]];',
                '        $reach = max(1, $reach);',
                '        for ($limit = $reach > PHP_INT_MAX - 32 ? PHP_INT_MAX : $reach + 32; ; $limit = $limit > intdiv(PHP_INT_MAX, 2) ? PHP_INT_MAX : $limit * 2) {',
                '            $answer = $this->collection()->aggregate([',
                '                [\'$match\' => $and === [] ? (object) [] : [\'$and\' => $and]],',
                '                [\'$project\' => $projection],',
                '                [\'$facet\' => [\'n\' => [[\'$count\' => \'n\']], \'top\' => [[\'$sort\' => [\'_d\' => 1, ' . $this->q($pk) . ' => 1]], [\'$limit\' => $limit]]]],',
                '            ])->toArray()[0] ?? [];',
                '            $total = (int) ($answer[\'n\'][0][\'n\'] ?? 0);',
                '            $top = array_values((array) ($answer[\'top\'] ?? []));',
                '            if ($top === []) {',
                '                return [\'rows\' => [], \'total\' => $total];',
                '            }',
                '            // the store\'s distance is within a fraction of a meter of the engine\'s: 2 m keep every row that can tie',
                '            $within = (float) $top[min($reach, count($top)) - 1][\'_d\'] + 2;',
                '            if (count($top) < $limit || (float) $top[count($top) - 1][\'_d\'] > $within) {',
                '                break;',
                '            }',
                '        }',
                '        $rows = [];',
                '        foreach ($top as $doc) {',
                '            if ((float) $doc[\'_d\'] <= $within) {',
                '                $rows[] = $this->hydrateSlim((array) $doc, $columns);',
                '            }',
                '        }',
                '',
                '        return [\'rows\' => $rows, \'total\' => $total];',
                '    }',
            ] : []),
            '',
            '    /**',
            '     * @param array<string, mixed> $filter',
            '     * @return list<array<string, mixed>>',
            '     */',
            '    private function rows(array $filter): array',
            '    {',
            '        $rows = [];',
            '        $options = [\'sort\' => [' . $this->q($pk) . ' => 1], \'projection\' => [\'_words\' => 0, \'_branch\' => 0, \'_wf\' => 0, \'_ws\' => 0]];',
            '        foreach ($this->collection()->find($filter, $options) as $doc) {',
            '            $rows[] = $this->hydrate((array) $doc);',
            '        }',
            '',
            '        return $rows;',
            '    }',
            '',
            '    /** @return array<string, mixed>|null */',
            '    public function find(string $id): ?array',
            '    {',
            '        $doc = Rows::find($this->collection(), ' . $this->q($pk) . ', $id);',
            '',
            '        return $doc === null ? null : $this->hydrate($doc);',
            '    }',
            '',
            '    /**',
            '     * @param array<string, mixed> $doc',
            '     * @return array<string, mixed>',
            '     */',
            '    private function hydrate(array $doc): array',
            '    {',
            '        // _id is Mongo bookkeeping, _position the store event id - neither is part of the row.',
            '        return [',
        ];
        $lines = array_merge($lines, $hydrate);
        $lines[] = '        ];';
        $lines[] = '    }';
        if ($searched) {
            $lines = array_merge($lines, [
                '',
                '    /**',
                '     * The values of `hydrate` for the columns a slim candidate carries.',
                '     *',
                '     * @param array<string, mixed> $doc',
                '     * @param list<string> $columns',
                '     * @return array<string, mixed>',
                '     */',
                '    private function hydrateSlim(array $doc, array $columns): array',
                '    {',
                '        $row = [];',
                '        foreach ($columns as $column) {',
                '            $row[$column] = match ($column) {',
                ...$slimCasts,
                '            };',
                '        }',
                '',
                '        return $row;',
                '    }',
            ]);
        }
        $lines[] = '';
        $lines[] = '    private function collection(): Collection';
        $lines[] = '    {';
        $lines[] = '        return $this->database->selectCollection(self::COLLECTION);';
        $lines[] = '    }';
        $lines[] = '}';

        $project->add(
            'src/' . $ctx . '/ReadModel/' . $class . '.php',
            $this->phpFile($rmNs, $uses, $lines),
        );
    }

    // ---- API controller -------------------------------------------------------------

    private function emitController(GeneratedProject $project, string $ns, BoundedContext $context): void
    {
        $ctx = Str::studly($context->name);
        $apiNs = $ns . '\\' . $ctx . '\\Api';
        $base = '/' . $context->name;

        $uses = [
            $ns . '\\Shared\\DomainViolation',
            $ns . '\\Shared\\Errors',
            $ns . '\\Shared\\EventStore\\SchemaMismatch',
            $ns . '\\Shared\\Http\\Payload',
            $ns . '\\Shared\\Ops\\Telemetry',
            $ns . '\\Shared\\Subscription\\Causation',
            'Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController',
            'Symfony\\Component\\HttpFoundation\\JsonResponse',
            'Symfony\\Component\\HttpFoundation\\Request',
            'Symfony\\Component\\HttpFoundation\\Response',
            'Symfony\\Component\\Routing\\Attribute\\Route',
            'Symfony\\Component\\Uid\\Uuid',
        ];

        $ctorArgs = [];
        $body = [];

        foreach ($context->aggregates as $aggregate) {
            $aggClass = Str::studly($aggregate->name);
            $serviceProp = Str::camel($aggregate->name) . 'Service';
            $uses[] = $ns . '\\' . $ctx . '\\Application\\' . $aggClass . 'Service';
            $ctorArgs[] = '        private readonly ' . $aggClass . 'Service $' . $serviceProp . ',';

            foreach ($aggregate->commands as $command) {
                $uses[] = $ns . '\\' . $ctx . '\\Domain\\Command\\' . Str::studly($command->name);
                $body[] = '';
                $body = array_merge($body, $this->commandAction($context, $command, $serviceProp, $base));
            }
        }

        foreach ($context->readModels as $readModel) {
            $finderProp = Str::camel($readModel->name) . 'Finder';
            $uses[] = $ns . '\\' . $ctx . '\\ReadModel\\' . Str::studly($readModel->name) . 'Finder';
            $ctorArgs[] = '        private readonly ' . Str::studly($readModel->name) . 'Finder $' . $finderProp . ',';
        }

        foreach ($context->queries as $query) {
            $readModel = $context->readModel($query->readModel);
            if ($readModel === null) {
                continue;
            }
            $finderProp = Str::camel($readModel->name) . 'Finder';
            $body[] = '';
            $body = array_merge($body, $this->queryAction($context, $query, $finderProp));
        }

        $uses = array_values(array_unique($uses));

        $lines = [
            'final class ' . $ctx . 'Controller extends AbstractController',
            '{',
            '    public function __construct(',
        ];
        $lines = array_merge($lines, $ctorArgs);
        $lines[] = '    ) {';
        $lines[] = '    }';
        $lines = array_merge($lines, $body);
        $lines[] = '';
        $lines[] = '    /** @return array<string, mixed>|null the fields, or null for a body that is no JSON object */';
        $lines[] = '    private function payload(Request $request): ?array';
        $lines[] = '    {';
        $lines[] = '        return Payload::fields($request->getContent());';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    /** The id the server span gave the request; a command the app sent to itself gets a new one. */';
        $lines[] = '    private function correlationId(Request $request): string';
        $lines[] = '    {';
        $lines[] = '        return (string) ($request->attributes->get(Telemetry::CORRELATION) ?? Uuid::v4()->toRfc4122());';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    /** What a command this app sent to itself was caused by; a request from outside carries none. */';
        $lines[] = '    private function causation(Request $request): ?string';
        $lines[] = '    {';
        $lines[] = '        $causation = $request->attributes->get(Causation::ATTRIBUTE);';
        $lines[] = '';
        $lines[] = '        return is_string($causation) && $causation !== \'\' ? $causation : null;';
        $lines[] = '    }';
        $lines[] = '}';

        $project->add(
            'src/' . $ctx . '/Api/' . $ctx . 'Controller.php',
            $this->phpFile($apiNs, $uses, $lines),
        );
    }

    /** @return list<string> */
    private function commandAction(BoundedContext $context, Command $command, string $serviceProp, string $base): array
    {
        $method = 'run' . Str::studly($command->name);
        $action = Str::controllerAction($command->name);
        $cmdClass = Str::studly($command->name);
        $routeName = $context->name . '_' . Str::snake($command->name);
        $path = $base . '/' . $command->name;

        $args = [];
        foreach ($command->data as $field) {
            $args[] = $this->castFromPayload($field);
        }
        $argList = implode(', ', $args);

        [$bodyCheck, $fieldCheck] = $this->payloadCheck($command);
        $lines = [
            '    #[Route(' . $this->q($path) . ', name: ' . $this->q($routeName) . ', methods: [\'POST\'])]',
            '    public function ' . $action . '(Request $request): JsonResponse',
            '    {',
            '        $data = $this->payload($request);',
            ...$bodyCheck,
            // a body that parsed goes to the router: its field refusal is a failed route (blueprint R3-6)
            '        $correlationId = $this->correlationId($request);',
            '',
            '        return Telemetry::route(Telemetry::COMMAND_ROUTER, ' . $this->q($command->domain . '.' . $command->aggregate . '.' . $command->name) . ', $correlationId, function () use ($request, $data, $correlationId): JsonResponse {',
            ...array_map(static fn (string $line): string => $line === '' ? '' : '    ' . $line, $fieldCheck),
        ];
        $inner = [];

        if ($command->lifecycle === Lifecycle::Create) {
            $call = '$id = $this->' . $serviceProp . '->' . $method . '(new ' . $cmdClass . '(' . $argList . '), $correlationId, $this->causation($request));';
            $success = 'return new JsonResponse([\'id\' => $id]);';
        } else {
            $call = '$this->' . $serviceProp . '->' . $method . '(new ' . $cmdClass . '(' . $argList . '), $correlationId, $this->causation($request));';
            $success = 'return new JsonResponse([\'id\' => (string) ($data[\'id\'] ?? \'\')]);';
        }

        $inner[] = '        try {';
        $inner[] = '            ' . $call;
        $inner[] = '';
        $inner[] = '            ' . $success;
        $inner[] = '        } catch (DomainViolation $e) {';
        $inner[] = '            [$status, $body, $headers] = Errors::toHttp($e, ' . $this->q($command->name) . ');';
        $inner[] = '';
        $inner[] = '            return new JsonResponse($body, $status, $headers);';
        $inner[] = '        } catch (SchemaMismatch $e) {';
        $inner[] = '            [$status, $body] = Errors::schemaMismatch(' . $this->q($command->name) . ', $e);';
        $inner[] = '';
        $inner[] = '            return new JsonResponse($body, $status);';
        $inner[] = '        }';
        foreach ($inner as $line) {
            $lines[] = $line === '' ? '' : '    ' . $line;
        }
        $lines[] = '        });';
        $lines[] = '    }';

        return $lines;
    }

    /** @return list<string> */
    private function queryAction(BoundedContext $context, Query $query, string $finderProp): array
    {
        // every query answers { items, total } through the engine, annotated or not (0008 §5)
        return QuerySpec::controllerAction($this->namespace, $context->name, $query, $finderProp);
    }

    /**
     * Refuses a body that is no JSON object (before the router), and a field of the wrong JSON type
     * (inside it), with 400.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function payloadCheck(Command $command): array
    {
        $types = [];
        foreach ($command->data as $field) {
            $types[] = $this->q($field->name) . ' => ' . $this->typeLiteral($field);
        }

        return [[
            '        if ($data === null) {',
            '            [$status, $body] = Errors::invalidInput(' . $this->q($command->name) . ');',
            '',
            '            return new JsonResponse($body, $status);',
            '        }',
        ], [
            '        $types = [' . implode(', ', $types) . '];',
            '        if (($misfit = Payload::check($data, $types)) !== null) {',
            '            [$status, $body] = Errors::invalidInput(' . $this->q($command->name) . ', $misfit[0], $misfit[1]);',
            '',
            '            return new JsonResponse($body, $status);',
            '        }',
        ]];
    }

    /** A field's type as the runtime checks it: the JSON type, with its item type or its properties' types when the model gives them. */
    private function typeLiteral(Field $field): string
    {
        if ($field->jsonType === 'array' && $field->element !== null) {
            return "['array', " . $this->typeLiteral($field->element) . ']';
        }
        if ($field->jsonType === 'object' && $field->nested !== []) {
            return "['object', [" . implode(', ', array_map(fn (Field $p): string => $this->q($p->name) . ' => ' . $this->typeLiteral($p), $field->nested)) . ']]';
        }

        return $this->q($field->jsonType);
    }

    private function castFromPayload(Field $field): string
    {
        $key = $this->q($field->name);
        $fallback = Types::defaultLiteral($field);

        return match ($field->jsonType) {
            'string' => '(string) ($data[' . $key . '] ?? ' . $fallback . ')',
            'boolean' => '(bool) ($data[' . $key . '] ?? ' . $fallback . ')',
            'integer' => '(int) ($data[' . $key . '] ?? ' . $fallback . ')',
            'number' => '(float) ($data[' . $key . '] ?? ' . $fallback . ')',
            default => '$data[' . $key . '] ?? null',
        };
    }

    // ---- Policy -> stream consumer (event reacts, dispatches a command) -----------

    private function emitPolicies(GeneratedProject $project, string $ns, Model $model): void
    {
        foreach ($model->policies as $policy) {
            $handleAgg = $model->aggregate($policy->handleContext, $policy->handleAggregate);
            $emitAgg = $model->aggregate($policy->emitContext, $policy->emitAggregate);
            if ($handleAgg === null || $emitAgg === null) {
                continue;
            }
            $event = $handleAgg->event($policy->handleEvent);
            $command = $this->commandOf($emitAgg, $policy->emitCommand);
            if ($event === null || $command === null) {
                continue;
            }

            $handleCtx = Str::studly($policy->handleContext);
            $emitCtx = Str::studly($policy->emitContext);
            $policyNs = $ns . '\\' . $emitCtx . '\\Policy';
            $class = Str::studly($policy->name) . 'Policy';
            $handleEventsClass = Str::studly($handleAgg->name) . 'Events';
            $cmdClass = Str::studly($command->name);
            $aggClass = Str::studly($emitAgg->name);
            $serviceProp = Str::camel($emitAgg->name) . 'Service';
            $method = 'run' . Str::studly($command->name);
            $handleIdKey = '$event->payload[' . $this->q(Str::camel($handleAgg->identityField)) . ']';
            $targetIdName = Str::camel($policy->handleAggregate) . 'Id'; // e.g. requestId

            // Map the emitted command's fields from the trigger event: the trigger
            // aggregate's identity is exposed as <aggregate>Id, the rest by name.
            // A declared mapping (proposal 0005) wins per field; the rest falls back to the
            // convention below, which is what that proposal documents as the default.
            $mapping = $policy->mapping === '' ? [] : Mapping::parse($policy->mapping);
            $resolve = fn (string $name): string => '$event->payload[' . $this->q(Str::camel($name)) . ']';

            $args = [];
            foreach ($command->data as $field) {
                if (isset($mapping[$field->name])) {
                    // Same cast the fallback applies: a stored payload is an untyped array and the
                    // command constructor is typed.
                    $args[] = Types::payloadCast($field, Feel::compile($mapping[$field->name], $resolve)['php']);
                } elseif ($field->name === $targetIdName) {
                    $args[] = '(string) (' . $handleIdKey . " ?? '')";
                } elseif ($event->data->has($field->name)) {
                    $args[] = Types::payloadCast($field, '$event->payload[' . $this->q(Str::camel($field->name)) . ']');
                } else {
                    $args[] = Types::defaultLiteral($field);
                }
            }

            $keyFn = 'key' . Str::studly($policy->name);
            $onFn = 'on' . Str::studly($policy->name);
            $targetId = Str::camel($emitAgg->identityField);
            $mintsTarget = $command->lifecycle === Lifecycle::Create && !$command->data->has($emitAgg->identityField);
            $keyBody = $mintsTarget
                ? ['        return $event->subject;']
                : [
                    '        $id = $this->command($event)->' . $targetId . ';',
                    '',
                    "        return \$id === '' ? \$event->subject : " . $this->q($this->subjectRoot($emitAgg) . '/') . ' . $id;',
                ];

            $uses = [
                $ns . '\\' . $handleCtx . '\\Domain\\Event\\' . $handleEventsClass,
                $ns . '\\' . $emitCtx . '\\Application\\' . $aggClass . 'Service',
                $ns . '\\' . $emitCtx . '\\Domain\\Command\\' . $cmdClass,
                $ns . '\\Shared\\Errors',
                $ns . '\\Shared\\EventStore\\EventConsumer',
                $ns . '\\Shared\\EventStore\\StoredEvent',
                $ns . '\\Shared\\DomainViolation',
                $ns . '\\Shared\\Subscription\\Causation',
            ];

            $lines = [
                '/**',
                ' * Policy `' . $policy->name . '`: reacts to ' . $policy->handleEvent . ' by dispatching',
                ' * ' . $policy->emitCommand . ' through the application service, from a durable cursor.',
                ' */',
                'final class ' . $class . ' implements EventConsumer',
                '{',
                '    public function __construct(private readonly ' . $aggClass . 'Service $' . $serviceProp . ')',
                '    {',
                '    }',
                '',
                '    public function subjectRoot(): string',
                '    {',
                '        return ' . $this->q($this->subjectRoot($handleAgg)) . ';',
                '    }',
                '',
                '    public function types(): array',
                '    {',
                '        return [' . $handleEventsClass . '::' . $this->eventConst($event) . '];',
                '    }',
                '',
                '    /** The lane of the reaction: its target subject, or the source subject when the command mints its target. */',
                '    public function ' . $keyFn . '(StoredEvent $event): ?string',
                '    {',
                ...$keyBody,
                '    }',
                '',
                '    public function ' . $onFn . '(StoredEvent $event): void',
                '    {',
                '        if ($event->type !== ' . $handleEventsClass . '::' . $this->eventConst($event) . ') {',
                '            return;',
                '        }',
                '',
                '        $command = $this->command($event);',
                '',
                '        try {',
                // the causation makes this reaction, handed in again after a crash or a lost answer, a no-op
                '            $this->' . $serviceProp . '->' . $method . '($command, $event->correlationId, Causation::causationId(' . $this->q(self::subscriptionId('policy', $policy->name)) . ', $event->id));',
                '        } catch (DomainViolation $e) {',
                '            // a domain refusal is final after one send; a lost race retries, a refusal of the command itself counts',
                '            if (!Errors::isRefusal($e)) {',
                '                throw $e;',
                '            }',
                "            fwrite(STDERR, sprintf('ERROR policy " . $policy->name . " command %s refused: %s%s', Causation::causationId(" . $this->q(self::subscriptionId('policy', $policy->name)) . ", \$event->id), \$e->getMessage(), PHP_EOL));",
                '        }',
                '    }',
                '',
                '    private function command(StoredEvent $event): ' . $cmdClass,
                '    {',
                '        return new ' . $cmdClass . '(' . implode(', ', $args) . ');',
                '    }',
                '}',
            ];

            $project->add('src/' . $emitCtx . '/Policy/' . $class . '.php', $this->phpFile($policyNs, $uses, $lines));
        }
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
            $handleAgg = $model->aggregate($policy->handleContext, $policy->handleAggregate);
            $emitAgg = $model->aggregate($policy->emitContext, $policy->emitAggregate);
            if (
                $handleAgg === null || $emitAgg === null
                || $handleAgg->event($policy->handleEvent) === null
                || $this->commandOf($emitAgg, $policy->emitCommand) === null
            ) {
                continue;
            }
            $out[] = [
                'class' => $ns . '\\' . Str::studly($policy->emitContext) . '\\Policy\\' . Str::studly($policy->name) . 'Policy',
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
                    $fields = [];
                    foreach ($event->data as $field) {
                        $fields[] = $this->q(Str::camel($field->name)) . ' => ' . $this->typeLiteral($field);
                    }
                    $entries[$event->type] = '        ' . $this->q($event->type) . ' => [' . implode(', ', $fields) . '],';
                }
            }
        }
        ksort($entries);
        $project->add('src/Shared/EventStore/EventTypes.php', $this->phpFile($ns . '\\Shared\\EventStore', [], [
            '/** Every event type of the model with its fields\' JSON types: what a stored event must fit to be read. */',
            'final class EventTypes',
            '{',
            '    public const FIELDS = [',
            ...array_values($entries),
            '    ];',
            '}',
        ]));
    }

    /**
     * One lane: a projector or a policy reading the store from its durable cursor. Decoding an event,
     * and handling it, are steps under the failure rule; a type it does not take is passed over.
     */
    private function emitObserveWorker(GeneratedProject $project, string $ns, Model $model): void
    {
        $consumers = $this->consumers($ns, $model);
        $uses = [
            $ns . '\\Shared\\EventStore\\EventConsumer',
            $ns . '\\Shared\\EventStore\\EventSchema',
            $ns . '\\Shared\\EventStore\\EventStream',
            $ns . '\\Shared\\EventStore\\EventTypes',
            $ns . '\\Shared\\Subscription\\Fanout',
            $ns . '\\Shared\\Subscription\\FailureRule',
            $ns . '\\Shared\\Subscription\\MongoSubscriptions',
            $ns . '\\Shared\\Subscription\\Registry',
            'Symfony\\Component\\Console\\Attribute\\AsCommand',
            'Symfony\\Component\\Console\\Command\\Command',
            'Symfony\\Component\\Console\\Input\\InputArgument',
            'Symfony\\Component\\Console\\Input\\InputInterface',
            'Symfony\\Component\\Console\\Output\\OutputInterface',
        ];
        $ctorArgs = [
            '        private readonly EventStream $stream,',
            '        private readonly MongoSubscriptions $subscriptions,',
        ];
        $map = [];
        foreach ($consumers as $consumer) {
            $uses[] = $consumer['class'];
            $ctorArgs[] = '        private readonly ' . $consumer['short'] . ' $' . $consumer['prop'] . ',';
            $prefix = $consumer['policy'] ? ['key', 'on'] : ['key', 'project'];
            $map[] = '            ' . $this->q($consumer['id']) . ' => [$this->' . $consumer['prop'] . ', $this->' . $consumer['prop'] . '->' . $prefix[0] . $consumer['item'] . '(...), $this->' . $consumer['prop'] . '->' . $prefix[1] . $consumer['item'] . '(...)],';
        }

        $lines = [
            '/**',
            ' * One lane of the worker role: a projector or a policy follows the store from its durable cursor',
            ' * under the family failure rule. A failing event is retried, then halts the lane on it; only an',
            ' * operator\'s `ops retry` or `ops skip` lets it go on.',
            ' */',
            '#[AsCommand(\'app:observe\', \'Run the projections and policies (all, or the ones named) against the event stream.\')]',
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
            '        /** @var list<string> $ids */',
            '        $ids = (array) $input->getArgument(\'subscription\');',
            '        /** @var array<string, array{0: EventConsumer, 1: \\Closure, 2: \\Closure}> $consumers */',
            '        $consumers = [',
            ...$map,
            '        ];',
            '        $ids = $ids === [] ? array_keys($consumers) : $ids;',
            '        foreach ($ids as $id) {',
            '            if (!isset($consumers[$id])) {',
            '                $output->writeln(\'No subscription \' . $id);',
            '',
            '                return Command::INVALID;',
            '            }',
            '        }',
            '        $log = static function (string $level, string $line) use ($output): void {',
            "            if (\$level === 'debug' && getenv('LOG_LEVEL') !== 'debug') {",
            '                return;',
            '            }',
            '            $output->writeln(strtoupper($level) . \' \' . $line);',
            '        };',
            '        $rule = new FailureRule(new Registry($this->subscriptions, $log), $log);',
            '        $fanout = new Fanout($rule, $this->subscriptions, $log);',
            '        foreach ($ids as $id) {',
            '            [$consumer, $key, $handle] = $consumers[$id];',
            '            $fanout->define(',
            '                $id,',
            '                $consumer->subjectRoot(),',
            '                $consumer->types(),',
            '                static fn (array $event) => EventSchema::decode($event, EventTypes::FIELDS),',
            '                $handle,',
            '                $key,',
            '            );',
            '        }',
            '        // the lanes are forked before any store connection opens, then the stored state is read',
            '        $fanout->forkLanes($this->subscriptions, $log);',
            '        $fanout->start();',
            '',
            '        return $fanout->follow($this->stream);',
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
            $ns . '\\Shared\\Process\\MongoProcessStore',
            $ns . '\\Shared\\Subscription\\MongoSubscriptions',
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
        ];
        foreach ($projectors as $projector) {
            $uses[] = $projector['class'];
            $ctorArgs[] = '        private readonly ' . $projector['short'] . ' $' . $projector['prop'] . ',';
        }
        $lanes = [];
        if ($consumers !== []) {
            // one process follows the store for every projection and policy: one feed connection, one pool of lanes
            $lanes[] = '            \'subscriptions\' => [PHP_BINARY, \'bin/console\', \'app:observe\'],';
        }
        if ($managers !== [] || $handlers !== []) {
            $lanes[] = '            \'process\' => [PHP_BINARY, \'bin/console\', \'app:process-managers\'],';
        }
        $carry = [];
        foreach ($projectors as $projector) {
            $carry[] = '        $this->subscriptions->carryOver(\'rows\', ' . $this->q($projector['id']) . ', $this->' . $projector['prop'] . '->lastPosition());';
        }
        foreach ($policies as $policy) {
            $carry[] = '        $this->subscriptions->carryOver(' . $this->q((string) $policy['old']) . ', ' . $this->q($policy['id']) . ', $this->formerCursor(' . $this->q((string) $policy['old']) . '));';
        }
        foreach ($managers as $manager) {
            $carry[] = '        $this->subscriptions->carryOver(' . $this->q($manager) . ', ' . $this->q(self::subscriptionId('pm', $manager)) . ', $this->formerProcessFeed(' . $this->q($manager) . '));';
            $carry[] = '        (new MongoProcessStore($this->database))->setup(' . $this->q($manager) . ');';
        }
        // every subscription holds its start before a lane reads, so a command the api takes once the worker is healthy is never missed
        $carry[] = '        $head = $this->eventStore->head();';
        foreach ($this->subscriptionEntries($model, $managers) as $entry) {
            $carry[] = '        $this->subscriptions->ensure(' . $this->q($entry['id']) . ', ' . ($entry['start'] === 'beginning' ? '-1' : '$head') . ');';
        }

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
            // a schema the read store cannot take (a stale index under the same name) is refused like a wrong credential
            '            Boot::probe([\'the read store\\\'s setup\' => function () use ($output): void {',
            '                $this->subscriptions->setup();',
            ...array_map(static fn (string $line): string => '        ' . $line, $carry),
            '                foreach ([' . implode(', ', array_map(fn (array $p): string => '$this->' . $p['prop'], $projectors)) . '] as $projector) {',
            '                    $rows = $projector->setup();',
            '                    if ($rows > 0) {',
            '                        $output->writeln($projector::class . \': words for \' . $rows . \' rows\');',
            '                    }',
            '                }',
            '            }], $log, null, EventStore::classify(...));',
            '        } catch (BootRefused $e) {',
            '            $output->writeln($e->getMessage());',
            '',
            '            return Boot::MISCONFIGURED;',
            '        }',
            // the lanes hold the store connections; this process only watches them
            '        $this->eventStore->close();',
            '',
            '        return (new Supervisor([',
            ...$lanes,
            '        ], static fn (string $line) => $output->writeln(\'[worker] \' . $line)))->run();',
            '    }',
            '',
            '    /** A policy\'s cursor under its former id: in the cursor collection, or in the former engine\'s table. */',
            '    private function formerCursor(string $id): ?int',
            '    {',
            '        $doc = $this->database->selectCollection(\'subscription_cursors\')->findOne([\'_id\' => $id]);',
            '        if ($doc !== null) {',
            '            return (int) $doc[\'position\'];',
            '        }',
            '',
            '        return $this->eventStore->formerPosition(\'subscriptions\', \'id\', $id);',
            '    }',
            '',
            '    private function formerProcessFeed(string $manager): ?int',
            '    {',
            '        $doc = $this->database->selectCollection(\'process_feed\')->findOne([\'_id\' => $manager]);',
            '        if ($doc !== null) {',
            '            return (int) $doc[\'position\'];',
            '        }',
            '',
            '        return $this->eventStore->formerPosition(\'process_feed\', \'manager\', $manager);',
            '    }',
            '}',
        ];
        $project->add('src/Shared/Console/WorkerCommand.php', $this->phpFile($ns . '\\Shared\\Console', array_values(array_unique($uses)), $lines));

        $boot = [
            '#[AsCommand(\'app:boot\', \'The boot probes and the event store\\\'s setup: exits non-zero on a configuration error.\')]',
            'final class BootCommand extends Command',
            '{',
            '    public function __construct(',
            '        private readonly EventStore $eventStore,',
            '        private readonly Database $database,',
            '    ) {',
            '        parent::__construct();',
            '    }',
            '',
            '    protected function execute(InputInterface $input, OutputInterface $output): int',
            '    {',
            '        try {',
            '            self::probeStores($this->eventStore, $this->database, static fn (string $line) => $output->writeln($line));',
            '        } catch (BootRefused $e) {',
            '            $output->writeln($e->getMessage());',
            '',
            '            return Boot::MISCONFIGURED;',
            '        }',
            '',
            '        return Command::SUCCESS;',
            '    }',
            '',
            '    /**',
            '     * Every store reached with this role\'s credential, then the event store\'s table: a role that',
            '     * finds its tables gone creates them, as on a fresh install.',
            '     *',
            '     * @throws BootRefused',
            '     */',
            '    public static function probeStores(EventStore $eventStore, Database $database, \\Closure $log): void',
            '    {',
            '        Boot::probe([',
            '            \'the event store\' => static fn () => $eventStore->probe(),',
            // a ping needs no credential; listing the app's collections does
            '            \'the read store\' => static function () use ($database): void {',
            '                iterator_to_array($database->listCollectionNames());',
            '            },',
            '        ], $log, null, EventStore::classify(...));',
            '        Boot::probe([\'the event store\\\'s setup\' => static fn () => $eventStore->setup(array_keys(array_merge(' . ($consulted === [] ? '[]' : implode(', ', $consulted)) . ')))], $log, null, EventStore::classify(...));',
            '    }',
            '}',
        ];
        $project->add('src/Shared/Console/BootCommand.php', $this->phpFile($ns . '\\Shared\\Console', [
            $ns . '\\Shared\\EventStore\\EventStore',
            $ns . '\\Shared\\Ops\\Boot',
            $ns . '\\Shared\\Ops\\BootRefused',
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

        $callArgs = ['$state', 'new ' . Str::studly($command->name) . '(' . implode(', ', $this->testCommandArgs($aggregate, $scenario, $command, $event)) . ')'];
        $guard = $this->commandGuard($aggregate, $command);
        if ($command->lifecycle !== Lifecycle::Create) {
            // A temporal guard adds a clock parameter; pass a fixed far-future value
            // so it never masks the transition/state guard the scenario is testing.
            if ($guard['usesToday']) {
                $callArgs[] = "'2099-01-01'";
            }
            if ($guard['usesNow']) {
                $callArgs[] = "'2099-01-01T00:00:00+00:00'";
            }
        }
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
        $lines[] = '        self::assertCount(' . count($expected) . ', $events);';
        foreach ($expected as $i => [$ev, $example]) {
            $lines[] = '        self::assertSame(' . $eventsClass . '::' . $this->eventConst($ev) . ', $events[' . $i . ']->type);';
            foreach ($ev->data as $field) {
                if (!array_key_exists($field->name, $example->data)) {
                    continue;
                }
                $lines[] = '        self::assertSame(' . var_export($example->data[$field->name], true)
                    . ', $events[' . $i . ']->data[' . $this->q(Str::camel($field->name)) . ']);';
            }
        }
        $lines[] = '    }';

        return $lines;
    }

    /** The command constructor arguments of a scenario, in command-schema order. */
    private function testCommandArgs(Aggregate $aggregate, Scenario $scenario, Command $command, Event $event): array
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

        $args = [];
        foreach ($command->data as $field) {
            $value = $scenario->commandData[$field->name] ?? $createSource[$field->name] ?? null;
            $args[] = $value === null && !array_key_exists($field->name, $scenario->commandData)
                ? Types::defaultLiteral($field)
                : var_export($value, true);
        }

        return $args;
    }

    /** A `['key' => value, ...]` payload literal over an event's schema (camelCase keys). */
    private function dataLiteral(Event $event, array $data): string
    {
        $parts = [];
        foreach ($event->data as $field) {
            $value = array_key_exists($field->name, $data)
                ? var_export($data[$field->name], true)
                : Types::defaultLiteral($field);
            $parts[] = $this->q(Str::camel($field->name)) . ' => ' . $value;
        }

        return $parts === [] ? '[]' : '[' . implode(', ', $parts) . ']';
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

    // ---- 0004 domain-console contract (dev-only surface) ----------------------------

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
            ' * Dev-only window onto the app for an external domain console (0004): the',
            ' * model catalog, the authoring BPMN and the raw event stream. Not part of',
            ' * the domain API — never expose it in production.',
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
        $project->add('.dockerignore', "vendor/\nvar/\n.env.local\n");
        $project->add('.env', $this->dotEnv($appName));
        $project->add('Makefile', $this->makefile());
        $project->add('bin/console', $this->binConsole($appName));
        $project->add('public/index.php', $this->publicIndex($appName));
        $project->add('src/Kernel.php', $this->kernel());
        $project->add('src/Shared/Errors.php', $this->errorsModule($ns, $model->boundaries !== []));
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
            '    public function __construct(public readonly string $id)',
            '    {',
            "        parent::__construct('The id may only hold letters, digits, _ and -');",
            '    }',
            '',
            "    public function errorCode(): string",
            '    {',
            "        return 'INVALID_ID';",
            '    }',
            '}',
        ]));
        $project->add('src/Shared/ConcurrencyViolation.php', $this->phpFile($ns . '\\Shared', [], ConcurrencySpec::concurrencyViolation()));
        $project->add('src/Shared/SubjectNotPristine.php', $this->phpFile($ns . '\\Shared', [], ConcurrencySpec::subjectNotPristine()));
        $project->add('src/Shared/Http/CorsSubscriber.php', $this->corsSubscriber($ns));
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
            'ext-mongodb' => '*',
            'mongodb/mongodb' => '^2.0',
            'nyholm/psr7' => '^1.8',
            'open-telemetry/api' => '^1.13',
            'open-telemetry/exporter-otlp' => '^1.6',
            'open-telemetry/sdk' => '^1.18',
            'symfony/console' => '^7.0',
            'symfony/dotenv' => '^7.0',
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
        $env = '';
        foreach (['APP_ENV' => 'prod', 'APP_DEBUG' => '"0"', ...$this->seam->environment($appName), 'MONGO_URL' => 'mongodb://readstore:27017', 'MONGO_DB' => self::READ_DATABASE, 'APP_CPUS' => (string) self::APP_CPUS] as $key => $value) {
            $env .= '      ' . $key . ': ' . (str_starts_with($value, '"') ? $value : '"' . $value . '"') . "\n";
        }
        $depends = "      " . $store . ":\n        condition: service_healthy\n      readstore:\n        condition: service_healthy\n";
        // both roles name one tag, so the second build is the first one's cache and both run the same digest
        $image = '${COMPOSE_PROJECT_NAME:-' . $name . '}-app';
        // the same CPU and memory budget for every app container of the family
        $limits = '    cpus: "' . self::APP_CPUS . "\"\n    mem_limit: 1g\n";

        return "# Generated stack: " . $store . " (the event store), readstore (MongoDB: read models, cursors, statuses, process instances), api and worker: one image in two roles.\n"
            . "services:\n"
            . $this->seam->composeService($appName)
            . <<<'YAML'
              readstore:
                image: mongo:7
                ports:
                  - "27018:27017"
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
            . "# Domain console: this stack serves the 0004 dev contract (/_dev/*); point the\n"
            . "# esdm-vue-reader viewer at http://localhost:8080 for commands, read models and events.\n\n"
            . "volumes:\n  " . $this->seam->volume() . ":\n  mongo-data:\n";
    }

    private function dotEnv(string $appName): string
    {
        $lines = ['APP_ENV=prod', 'APP_DEBUG=0', 'APP_SECRET=2f1c0d9e8b7a6f5e4d3c2b1a09f8e7d6'];
        foreach ($this->seam->environment($appName) as $key => $value) {
            $lines[] = $key . '=' . $value;
        }
        $lines[] = 'MONGO_URL=mongodb://readstore:27017';
        $lines[] = 'MONGO_DB=' . self::READ_DATABASE;

        return implode("\n", $lines) . "\n";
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

    private function corsSubscriber(string $ns): string
    {
        return $this->phpFile($ns . '\\Shared\\Http', [
            'Symfony\\Component\\EventDispatcher\\EventSubscriberInterface',
            'Symfony\\Component\\HttpFoundation\\Response',
            'Symfony\\Component\\HttpKernel\\Event\\RequestEvent',
            'Symfony\\Component\\HttpKernel\\Event\\ResponseEvent',
            'Symfony\\Component\\HttpKernel\\KernelEvents',
        ], [
            '/**',
            ' * Dev-stack CORS so an external domain console (0004) can call the API',
            ' * cross-origin. Production deployments should drop or restrict this.',
            ' */',
            'final class CorsSubscriber implements EventSubscriberInterface',
            '{',
            '    public static function getSubscribedEvents(): array',
            '    {',
            "        return [KernelEvents::REQUEST => ['onRequest', 250], KernelEvents::RESPONSE => 'onResponse'];",
            '    }',
            '',
            '    public function onRequest(RequestEvent $event): void',
            '    {',
            "        if (\$event->getRequest()->getMethod() === 'OPTIONS') {",
            "            \$event->setResponse(new Response('', Response::HTTP_NO_CONTENT));",
            '        }',
            '    }',
            '',
            '    public function onResponse(ResponseEvent $event): void',
            '    {',
            '        $headers = $event->getResponse()->headers;',
            "        \$headers->set('Access-Control-Allow-Origin', '*');",
            "        \$headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');",
            "        \$headers->set('Access-Control-Allow-Headers', 'Content-Type');",
            '    }',
            '}',
        ]);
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
            public function __construct(
                private readonly string $url,
                private readonly string $database,
            ) {
            }

            public function create(): Database
            {
                return (new Client($this->url))->selectDatabase($this->database, [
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
            secret: '%env(APP_SECRET)%'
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

    private function servicesYaml(string $source): string
    {
        $sourceYaml = "'" . str_replace("'", "''", $source) . "'";
        $model = $this->model ?? throw new \LogicException('no model');
        // every subscription health lists: projections, policies, handlers and the process managers' feeds
        $handlers = '';
        foreach ($this->subscriptionIds($model, array_map(static fn ($pm): string => $pm->name, ProcessSpec::compiled($model))) as $id) {
            $handlers .= '                - ' . $id . "\n";
        }
        $managers = '';
        foreach (ProcessSpec::compiled($model) as $pm) {
            $managers .= "                - '" . str_replace("'", "''", $pm->name) . "'\n";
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
                        - '../src/Shared/Process/FeedEvent.php'

            YAML
            . $this->seam->connectionService()
            . "    App\\Shared\\EventStore\\EventStore:\n        arguments:\n            \$source: " . $sourceYaml . "\n\n"
            . "    App\\Shared\\Process\\StoreEventFeed:\n        arguments:\n            \$fields: !php/const App\\Shared\\EventStore\\EventTypes::FIELDS\n\n"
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

        The app serves the **domain-console contract** (esdm-extensions 0004) in dev:
        `GET /_dev/catalog` (model catalog), `GET /_dev/bpmn` (authoring diagram) and
        `GET /_dev/events` (newest slice of the event stream), plus permissive CORS. Point the
        stack-agnostic **esdm-vue-reader** viewer at `http://localhost:8080`. The `/_dev/*`
        surface is a dev window: do not expose it in production.

        ## Extending the application

        Everything here is derived from the ESDM model. To change behavior, change the
        **model** and regenerate: commands and events for the write side, a **policy** for
        "whenever X happened, do Y", **read models** for other views of the data.

        MD;
    }

    // ---- 0004 catalog (the app's self-description for the console) -------------------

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
                $params = [];
                foreach ($query->parameters as $field) {
                    $params[] = ['name' => $field->name, 'type' => $field->jsonType];
                }
                $entry = [
                    'name' => $query->name,
                    'path' => $base . '/' . $query->name,
                    'kind' => $query->parameters->fields !== [] ? 'get' : 'list',
                    'params' => $params,
                    'readModel' => $query->readModel,
                ];
                foreach ($context->readModels as $readModel) {
                    if ($readModel->name === $query->readModel) {
                        $entry = array_replace($entry, QuerySpec::catalogEntry($query, $readModel));
                    }
                }
                $queries[] = $entry;
            }

            $readModels = [];
            foreach ($context->readModels as $readModel) {
                $columns = [];
                foreach ($readModel->columns as $column) {
                    // Use the snake_case document key — that is the key the finder returns.
                    $columns[] = ['name' => Str::snake($column->name), 'type' => $column->jsonType, 'identity' => $column->isIdentity];
                }
                $listPath = null;
                foreach ($context->queries as $query) {
                    if ($query->readModel === $readModel->name && $query->parameters->fields === []) {
                        $listPath = $base . '/' . $query->name;
                        break;
                    }
                }

                // Attach the aggregate's state machine when this read model carries
                // a `status` column — so the console can show the lifecycle per row.
                $stateMachine = null;
                $projectedAggregate = null;
                foreach ($readModel->projections as $projection) {
                    $projectedAggregate = $this->aggregateOf($context, $projection->aggregate);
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

        $catalog = ['domain' => $model->domain, 'contexts' => $contexts];
        $systems = ExternalSpec::catalog($model, $this->wiring);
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

    /** The `use` lines of the event-constant classes a projector needs. */
    private function eventsClassesOf(string $ns, BoundedContext $context, array $events): array
    {
        $uses = [];
        foreach ($events as $event) {
            $ctx = Str::studly($event->boundedContext);
            $uses[$ns . '\\' . $ctx . '\\Domain\\Event\\' . Str::studly($event->aggregate) . 'Events'] = true;
        }

        return array_keys($uses);
    }

    private function eventConst(Event $event): string
    {
        return strtoupper(Str::snake($event->name));
    }

    private function primaryKeyColumn(ReadModel $readModel): string
    {
        foreach ($readModel->columns as $column) {
            if ($column->isIdentity) {
                return Str::snake($column->name);
            }
        }

        $first = $readModel->columns->fields[0] ?? null;

        return $first !== null ? Str::snake($first->name) : 'id';
    }

    /** @return list<Event> */
    private function projectedEvents(BoundedContext $context, ReadModel $readModel): array
    {
        $events = [];
        if ($readModel->projections !== []) {
            foreach ($readModel->projections as $projection) {
                $aggregate = $this->aggregateOf($context, $projection->aggregate);
                $event = $aggregate?->event($projection->event);
                if ($event !== null) {
                    $events[] = $event;
                }
            }

            return $events;
        }

        foreach ($context->aggregates as $aggregate) {
            foreach ($aggregate->events as $event) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /** @param list<Event> $events */
    private function anchorEvent(array $events): ?Event
    {
        foreach ($events as $event) {
            if ($event->lifecycle === Lifecycle::Create) {
                return $event;
            }
        }

        return $events[0] ?? null;
    }

    private function aggregateOf(BoundedContext $context, string $name): ?Aggregate
    {
        foreach ($context->aggregates as $aggregate) {
            if ($aggregate->name === $name) {
                return $aggregate;
            }
        }

        return null;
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
