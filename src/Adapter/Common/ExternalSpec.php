<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Adapter\Symfony\Types;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\Mapping;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Rules\Wiring;
use Esdm\Generator\Support\Str;

/**
 * Proposal 0010 for both targets: a client per outbound system with a method per call, a handler class per event
 * handler that calls one, and a controller per inbound system whose routes check the token and send exactly one command
 * through the app's own command route.
 *
 * @phpstan-import-type System from Wiring
 * @phpstan-import-type Value from Wiring
 * @phpstan-import-type Route from Wiring
 * @phpstan-import-type Handler from Wiring
 */
final class ExternalSpec
{
    /** @return list<string> the handler classes, for the worker */
    public static function emit(GeneratedProject $project, string $ns, Model $model): array
    {
        $plan = Wiring::plan($model);
        if ($model->externalSystems['catalog'] === []) {
            return [];
        }
        Runtime::add($project, $ns, 'Shared/External');
        foreach ($plan['systems'] as $name => $system) {
            $project->add('src/External/' . Str::studly($name) . 'Client.php', self::client($ns, $name, $system));
        }
        $routes = [];
        foreach ($plan['routes'] as $route) {
            $routes[$route['system']][] = $route;
        }
        foreach ($routes as $name => $of) {
            $project->add('src/External/' . Str::studly($name) . 'HooksController.php', self::hooks($ns, $name, $of));
        }
        $project->add('src/Shared/External/MongoCallLog.php', self::callLog($ns));

        $classes = [];
        foreach ($plan['handlers'] as $handler) {
            $class = Str::studly($handler['name']) . 'Handler';
            $project->add('src/External/' . $class . '.php', self::handler($ns, $handler));
            $classes[] = $class;
        }

        return $classes;
    }

    /** @param System $system */
    private static function client(string $ns, string $name, array $system): string
    {
        $methods = [];
        foreach ($system['calls'] as $capability => $call) {
            $about = [
                'system' => $name,
                'capability' => $capability,
                'method' => $call['method'],
                'path' => $call['path'],
                'base' => $system['base'],
                'env' => $system['env'],
                'auth' => $system['auth'],
                'times' => $call['times'],
                'backoff' => $call['backoff'],
                'log' => $call['log'],
            ];
            $methods[] = '';
            $methods[] = '    /**';
            $methods[] = '     * @param array<string, mixed>|null $event';
            $methods[] = '     * @param array<string, mixed>|null $command';
            $methods[] = '     */';
            $methods[] = '    public function ' . Str::camel($capability) . '(?array $event = null, ?array $command = null): int';
            $methods[] = '    {';
            $methods[] = '        return ExternalCall::send([';
            foreach ($about as $key => $value) {
                $methods[] = '            ' . var_export($key, true) . ' => ' . Types::phpLiteral($value) . ',';
            }
            $methods[] = '        ], ' . self::values($call['params']) . ', ' . (in_array($call['method'], ['GET', 'HEAD'], true) ? 'null' : self::values($call['body'])) . ');';
            $methods[] = '    }';
        }
        foreach ($system['stubs'] as $capability) {
            $methods[] = '';
            $methods[] = '    /** The model names it and no wiring file declares its call. */';
            $methods[] = '    public function ' . Str::camel($capability) . '(?array $event = null, ?array $command = null): never';
            $methods[] = '    {';
            $methods[] = '        throw new NotWired(' . var_export(sprintf('%s.%s is not wired: declare a call in external-systems/outbound/%s.yaml', $name, $capability, $name), true) . ');';
            $methods[] = '    }';
        }
        $code = implode("\n", $methods);
        $uses = array_filter([
            'External\\ExternalCall' => 'ExternalCall::',
            'External\\NotWired' => 'new NotWired(',
            'Feel\\Feel' => ' Feel::',
        ], static fn (string $used): bool => str_contains(str_replace('(Feel::', '( Feel::', $code), $used));

        return implode("\n", [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $ns . '\\External;',
            '',
            ...array_map(static fn (string $class): string => 'use ' . $ns . '\\Shared\\' . $class . ';', array_keys($uses)),
            '',
            '/** The outbound calls of `' . $name . '` (proposal 0010), one typed method per capability. */',
            'final class ' . Str::studly($name) . 'Client',
            '{',
            '    public const SYSTEM = ' . var_export($name, true) . ';',
            ...$methods,
            '}',
            '',
        ]);
    }

    /** @param array<string, Value> $values */
    private static function values(array $values): string
    {
        if ($values === []) {
            return '[]';
        }
        $lines = [];
        foreach ($values as $name => $value) {
            $lines[] = '            ' . var_export((string) $name, true) . ' => ' . ($value['from'] === null
                ? Types::phpLiteral($value['value'])
                : 'ExternalCall::typed(' . var_export($value['type'], true) . ', ' . Feel::compile($value['from'], static fn (string $root): string => '$' . $root) . ')') . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n        ]";
    }

    /** @param Handler $handler */
    private static function handler(string $ns, array $handler): string
    {
        $deps = [];
        $calls = [];
        foreach ($handler['calls'] as ['system' => $system, 'capability' => $capability]) {
            $prop = Str::camel($system);
            $deps[$prop] = '        private readonly ' . Str::studly($system) . 'Client $' . $prop . ',';
            $calls[] = '            fn () => $this->' . $prop . '->' . Str::camel($capability) . '($event),';
        }
        $constraints = [];
        foreach ($handler['constraints'] as ['name' => $name, 'node' => $node]) {
            $constraints[] = '        if (!' . Feel::predicate($node, static fn (string $field): string => '($event[' . var_export(Str::camel($field), true) . '] ?? null)') . ') {';
            $constraints[] = '            ExternalCall::skipped(' . var_export($handler['name'], true) . ', ' . var_export($name, true) . ');';
            $constraints[] = '';
            $constraints[] = '            return;';
            $constraints[] = '        }';
        }

        return implode("\n", [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $ns . '\\External;',
            '',
            'use ' . $ns . '\\Shared\\External\\ExternalCall;',
            'use ' . $ns . '\\Shared\\External\\HandlerDefinition;',
            ...($constraints === [] ? [] : ['use ' . $ns . '\\Shared\\Feel\\Feel;']),
            '',
            '/** Event handler `' . $handler['name'] . '`: its external calls, run after the commit (proposal 0010). */',
            'final class ' . Str::studly($handler['name']) . 'Handler implements HandlerDefinition',
            '{',
            '    public function __construct(',
            ...array_values($deps),
            '    ) {',
            '    }',
            '',
            '    public function name(): string',
            '    {',
            '        return ' . var_export($handler['name'], true) . ';',
            '    }',
            '',
            '    public function types(): array',
            '    {',
            '        return [' . implode(', ', array_map(static fn (string $t): string => var_export($t, true), $handler['types'])) . '];',
            '    }',
            '',
            '    public function handle(array $event): void',
            '    {',
            ...$constraints,
            '        ExternalCall::runEffects([',
            ...$calls,
            '        ], ' . var_export($handler['name'], true) . ');',
            '    }',
            '}',
            '',
        ]);
    }

    /** @param list<Route> $routes */
    private static function hooks(string $ns, string $system, array $routes): string
    {
        $actions = [];
        foreach ($routes as $route) {
            $command = $route['command'];
            $payload = [];
            foreach ($route['payload'] as $field => $node) {
                $php = Feel::compile($node, static fn (string $name): string => '($body[' . var_export($name, true) . '] ?? null)');
                $payload[] = Mapping::entry((string) $field, $php, $command->data->field((string) $field));
            }
            $actions[] = '';
            $actions[] = '    #[Route(' . var_export($route['path'], true) . ', name: ' . var_export('hooks_' . Str::snake($system) . '_' . Str::snake($route['name']), true) . ', methods: [\'POST\'])]';
            $actions[] = '    public function ' . Str::controllerAction($route['name']) . '(Request $request): JsonResponse';
            $actions[] = '    {';
            $actions[] = '        return $this->receive(';
            $actions[] = '            $request,';
            $actions[] = '            ' . var_export($route['token']['kind'], true) . ',';
            $actions[] = '            ' . var_export($route['token']['env'], true) . ',';
            $actions[] = '            ' . var_export($route['token']['header'], true) . ',';
            $actions[] = '            ' . var_export($command->domain . '.' . $command->aggregate . '.' . $command->name, true) . ',';
            $actions[] = '            static fn (array $body): array => [' . implode(', ', $payload) . '],';
            $actions[] = '            ' . $route['status'] . ',';
            $actions[] = '            ' . ($route['idempotent'] ? 'true' : 'false') . ',';
            $actions[] = '        );';
            $actions[] = '    }';
        }

        $template = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace __NS__\External;

        use __NS__\Shared\Command\Commands;
        use __NS__\Shared\Errors;
        use __NS__\Shared\External\CallLog;
        use __NS__\Shared\External\Signature;
        use __NS__\Shared\Feel\Feel;
        use __NS__\Shared\Http\Body;
        use __NS__\Shared\Http\Payload;
        use __NS__\Shared\Ops\Telemetry;
        use Symfony\Component\HttpFoundation\JsonResponse;
        use Symfony\Component\HttpFoundation\Request;
        use Symfony\Component\HttpKernel\Attribute\AsController;
        use Symfony\Component\Routing\Attribute\Route;

        /** The inbound routes of `__SYSTEM__` (proposal 0010): token first, then exactly one command. The outside never writes an event. */
        #[AsController]
        final class __CLASS__
        {
            public function __construct(
                private readonly Commands $commands,
                private readonly CallLog $calls,
            ) {
            }
        __ACTIONS__

            /** @param \Closure(array<string, mixed>): array<string, mixed> $payload */
            private function receive(Request $request, string $kind, string $env, string $header, string $command, \Closure $payload, int $status, bool $idempotent): JsonResponse
            {
                $raw = Body::read($request);
                if (!Signature::signatureOk($kind, $env, $request->headers->get($header), $raw)) {
                    [$refused, $answer] = Errors::unauthorized();

                    return new JsonResponse($answer, $refused);
                }
                $body = Payload::read($raw)->fields(['type' => 'object']);
                $fingerprint = hash('sha256', $request->getPathInfo() . "\n" . $raw);
                if ($idempotent && ($seen = $this->calls->seen($fingerprint)) !== null) {
                    return new JsonResponse($seen, $status);
                }
                // without the note of the read store the event store still knows the command by its causation
                $causation = $idempotent ? 'inbound:' . $fingerprint : null;
                $result = ['id' => $this->commands->route($command, Payload::outside($payload($body)), Telemetry::correlationId($request), $causation)];
                if ($idempotent) {
                    $this->calls->remember($fingerprint, $result);
                }

                return new JsonResponse($result, $status);
            }
        }

        PHP;

        return strtr($template, [
            '__NS__' => $ns,
            '__SYSTEM__' => $system,
            '__CLASS__' => Str::studly($system) . 'HooksController',
            '__ACTIONS__' => implode("\n", $actions),
        ]);
    }

    /**
     * Per system what each capability is wired to, so a reader sees every door the domain has (1003 section 2).
     *
     * @return list<array<string, mixed>>
     */
    public static function catalog(Model $model): array
    {
        $plan = Wiring::plan($model);
        $out = [];
        foreach ($model->externalSystems['catalog'] as $system => $entry) {
            $calls = $plan['systems'][$system]['calls'] ?? [];
            $routes = [];
            foreach ($plan['routes'] as $route) {
                if ($route['system'] === $system) {
                    $routes[] = ['capability' => $route['capability'], 'path' => $route['path'], 'command' => $route['command']->name];
                }
            }
            $paths = array_column(array_reverse($routes), 'path', 'capability');
            $out[] = [
                'name' => (string) $system,
                'direction' => $entry['direction'],
                'category' => $entry['category'],
                'capabilities' => array_map(static fn (string $name): array => ['name' => $name] + match (true) {
                    isset($calls[$name]) => ['wired' => 'call', 'method' => $calls[$name]['method'], 'path' => $calls[$name]['path']],
                    isset($paths[$name]) => ['wired' => 'route', 'method' => 'POST', 'path' => $paths[$name]],
                    default => ['wired' => 'stub'],
                }, $entry['capabilities']),
                'routes' => $routes,
            ];
        }

        return $out;
    }

    /** @return list<string> the handlers whose external calls run after the commit, each a subscription of its own */
    public static function handlerNames(Model $model): array
    {
        return array_column(Wiring::plan($model)['handlers'], 'name');
    }

    /** The call log of idempotent inbound routes, in `inbound_calls` (1001 section 4). */
    public static function callLog(string $ns): string
    {
        return str_replace('__NS__', $ns, <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace __NS__\Shared\External;

        use MongoDB\Database;

        final class MongoCallLog implements CallLog
        {
            public const COLLECTION = 'inbound_calls';

            public function __construct(private readonly Database $database)
            {
            }

            public function seen(string $fingerprint): ?array
            {
                $doc = $this->database->selectCollection(self::COLLECTION)->findOne(['_id' => $fingerprint], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
                if ($doc === null) {
                    return null;
                }

                // an older release kept the answer as JSON text
                return is_string($doc['answer']) ? (array) json_decode($doc['answer'], true) : (array) $doc['answer'];
            }

            /** The first answer of a call stays: a racing repeat does not overwrite it. */
            public function remember(string $fingerprint, array $answer): void
            {
                $this->database->selectCollection(self::COLLECTION)->updateOne(['_id' => $fingerprint], ['$setOnInsert' => ['answer' => $answer]], ['upsert' => true]);
            }
        }

        PHP);
    }
}
