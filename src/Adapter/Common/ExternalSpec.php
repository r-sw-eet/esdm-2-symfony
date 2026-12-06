<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Support\Str;

/**
 * Proposal 0010 for both PHP targets: a typed client per outbound system, a handler class per
 * event handler that calls one, and a controller per inbound system whose routes check the token
 * and send exactly one command through the app's own command route.
 */
final class ExternalSpec
{
    private const SECRET_PATTERN = '/^(sk|pk|rk|xox[abp]|ghp|glpat|AKIA)[-_A-Za-z0-9]{8,}/';

    /**
     * @param array{outbound: array<string, array<string, mixed>>, inbound: array<string, array<string, mixed>>} $wiring
     * @return list<string> the handler classes, for the worker
     */
    public static function emit(GeneratedProject $project, string $ns, Model $model, array $wiring): array
    {
        $catalog = (array) ($model->externalSystems['catalog'] ?? []);
        $handlers = (array) ($model->externalSystems['handlers'] ?? []);
        if ($catalog === [] && $wiring['outbound'] === [] && $wiring['inbound'] === []) {
            return [];
        }
        self::validate($model, $catalog, $wiring);
        Runtime::add($project, $ns, 'Shared/External');

        foreach ($catalog as $system => $entry) {
            if (in_array($entry['direction'], ['outbound', 'bidirectional'], true)) {
                $project->add('src/External/' . Str::studly($system) . 'Client.php', self::client($ns, $system, $entry, $wiring['outbound'][$system] ?? null, $wiring['inbound'][$system] ?? null));
            }
        }
        foreach ($wiring['inbound'] as $system => $document) {
            $project->add('src/External/' . Str::studly($system) . 'HooksController.php', self::hooks($ns, $model, $system, $document));
        }
        $project->add('src/Shared/External/MongoCallLog.php', self::callLog($ns));

        $classes = [];
        foreach ($handlers as $handler) {
            if ($handler['calls'] === []) {
                continue;
            }
            $class = Str::studly($handler['name']) . 'Handler';
            $project->add('src/External/' . $class . '.php', self::handler($ns, $model, $handler, $wiring['outbound']));
            $classes[] = $class;
        }

        return $classes;
    }

    /**
     * @param array<string, array{direction: string, capabilities: list<string>}> $catalog
     * @param array{outbound: array<string, array<string, mixed>>, inbound: array<string, array<string, mixed>>} $wiring
     */
    private static function validate(Model $model, array $catalog, array $wiring): void
    {
        foreach (['outbound', 'inbound'] as $side) {
            foreach ($wiring[$side] as $system => $document) {
                $entry = $catalog[$system] ?? null;
                if ($entry === null) {
                    throw new QuerySpecException(sprintf('%s/%s.yaml: %s is not an external-system of the catalog', $side, $system, $system), '0010-E1');
                }
                if (!in_array($entry['direction'], [$side, 'bidirectional'], true)) {
                    throw new QuerySpecException(sprintf('%s/%s.yaml: %s is %s, so it has no %s side', $side, $system, $system, $entry['direction'], $side), '0010-E1');
                }
                $keys = $side === 'outbound'
                    ? array_keys((array) ($document['calls'] ?? []))
                    : array_map(static fn (array $r): string => (string) ($r['capability'] ?? ''), array_values((array) ($document['routes'] ?? [])));
                foreach ($keys as $capability) {
                    if (!in_array($capability, $entry['capabilities'], true)) {
                        throw new QuerySpecException(sprintf('%s/%s.yaml: %s is no capability of %s', $side, $system, $capability, $system), '0010-E2');
                    }
                }
                $envs = $side === 'outbound'
                    ? [is_array($document['auth'] ?? null) ? ($document['auth']['env'] ?? null) : null]
                    : array_map(static fn (array $r): mixed => $r['token']['env'] ?? null, array_values((array) ($document['routes'] ?? [])));
                foreach (array_filter($envs) as $env) {
                    if (str_contains((string) $env, '=') || strlen((string) $env) > 40 || preg_match(self::SECRET_PATTERN, (string) $env) === 1) {
                        throw new QuerySpecException(sprintf('%s/%s.yaml: %s looks like a secret, not an env var name', $side, $system, substr((string) $env, 0, 6) . '...'), '0010-E3');
                    }
                }
            }
        }
        foreach ($wiring['inbound'] as $system => $document) {
            foreach ((array) ($document['routes'] ?? []) as $name => $route) {
                self::routeCommand($model, $system, (string) $name, (array) $route);
            }
        }
    }

    /**
     * @param array<string, mixed> $route
     * @return array{0: \Esdm\Generator\Model\Command, 1: string} the command and the payload as PHP over `$body`
     */
    private static function routeCommand(Model $model, string $system, string $name, array $route): array
    {
        $target = (array) ($route['command'] ?? []);
        $command = null;
        foreach ($model->aggregate((string) ($target['boundedContext'] ?? ''), (string) ($target['aggregate'] ?? ''))?->commands ?? [] as $candidate) {
            if ($candidate->name === ($target['name'] ?? null)) {
                $command = $candidate;
            }
        }
        if ($command === null) {
            throw new QuerySpecException(sprintf('inbound/%s.yaml %s: the command is no command of the model', $system, $name), '0010-E4');
        }
        try {
            $ast = Feel::parse((string) ($route['payload'] ?? ''));
            if (($ast['t'] ?? '') !== 'ctx') {
                throw new FeelException('the payload is a FEEL context { field: expression }');
            }
            $fields = array_map(static fn ($f): string => $f->name, $command->data->fields);
            foreach (array_keys($ast['entries']) as $field) {
                if (!in_array($field, $fields, true)) {
                    throw new FeelException(sprintf('%s is not a field of %s', $field, $command->name));
                }
            }
            foreach ($command->data->fields as $field) {
                if ($field->required && !isset($ast['entries'][$field->name])) {
                    throw new FeelException(sprintf('the payload misses the required %s', $field->name));
                }
            }
            $php = Feel::compile($ast, static fn (string $id): string => '($body[' . var_export($id, true) . '] ?? null)')['php'];
        } catch (FeelException $e) {
            throw new QuerySpecException(sprintf('inbound/%s.yaml %s: %s', $system, $name, $e->getMessage()), '0010-E4');
        }

        return [$command, $php];
    }

    /**
     * @param array{direction: string, capabilities: list<string>} $entry
     * @param array<string, mixed>|null $outbound
     * @param array<string, mixed>|null $inbound
     */
    private static function client(string $ns, string $system, array $entry, ?array $outbound, ?array $inbound): string
    {
        $calls = (array) ($outbound['calls'] ?? []);
        $routed = array_map(static fn (array $r): string => (string) ($r['capability'] ?? ''), array_values((array) ($inbound['routes'] ?? [])));
        $auth = is_array($outbound['auth'] ?? null) ? $outbound['auth'] : [];
        $base = (string) ($outbound['base-url'] ?? '');
        $methods = [];
        foreach ($entry['capabilities'] as $capability) {
            $method = Str::camel($capability);
            if (in_array($capability, $routed, true)) {
                continue;
            }
            $call = $calls[$capability] ?? null;
            if ($call === null) {
                $methods[] = '';
                $methods[] = '    /** Not wired: the catalog names it, no wiring file declares its call (0010 W1). */';
                $methods[] = '    public function ' . $method . '(?array $event = null, ?array $command = null): never';
                $methods[] = '    {';
                $methods[] = '        throw new NotWired(' . var_export($system . '.' . $capability . ' is not wired', true) . ');';
                $methods[] = '    }';
                continue;
            }
            $body = [];
            foreach ((array) ($call['body'] ?? []) as $field => $spec) {
                $body[] = '            ' . var_export((string) $field, true) . ' => ' . self::bodyValue($system, $capability, (string) $field, (array) $spec) . ',';
            }
            $path = (string) ($call['path'] ?? '/');
            $pathPhp = var_export($path, true);
            if (preg_match_all('/\{([A-Za-z0-9_]+)\}/', $path, $holes) > 0) {
                $pathPhp = 'strtr(' . $pathPhp . ', [' . implode(', ', array_map(
                    static fn (string $hole): string => var_export('{' . $hole . '}', true) . ' => rawurlencode((string) ($command[' . var_export($hole, true) . '] ?? $event[' . var_export($hole, true) . '] ?? \'\'))',
                    $holes[1],
                )) . '])';
            }
            $retry = (array) ($call['retry'] ?? []);
            $methods[] = '';
            $methods[] = '    /**';
            $methods[] = '     * @param array<string, mixed>|null $event';
            $methods[] = '     * @param array<string, mixed>|null $command';
            $methods[] = '     */';
            $methods[] = '    public function ' . $method . '(?array $event = null, ?array $command = null): int';
            $methods[] = '    {';
            $methods[] = '        return ExternalCall::send(';
            $methods[] = '            ' . var_export($system, true) . ',';
            $methods[] = '            ' . var_export($capability, true) . ',';
            $methods[] = '            ' . var_export(strtoupper((string) ($call['method'] ?? 'POST')), true) . ',';
            $methods[] = '            ExternalCall::baseUrl(' . var_export($system, true) . ', ' . var_export($base, true) . ') . ' . $pathPhp . ',';
            $methods[] = '            [';
            foreach ($body as $line) {
                $methods[] = '    ' . $line;
            }
            $methods[] = '            ],';
            $methods[] = '            ' . self::literal($auth) . ',';
            $methods[] = '            ' . (int) ($retry['times'] ?? 1) . ',';
            $methods[] = '            ' . var_export(self::seconds($retry['backoff'] ?? null), true) . ',';
            $methods[] = '        );';
            $methods[] = '    }';
        }

        return implode("\n", [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $ns . '\\External;',
            '',
            'use ' . $ns . '\\Shared\\External\\ExternalCall;',
            'use ' . $ns . '\\Shared\\External\\NotWired;',
            '',
            '/** The outbound calls of `' . $system . '` (proposal 0010), one typed method per capability. */',
            'final class ' . Str::studly($system) . 'Client',
            '{',
            '    public const SYSTEM = ' . var_export($system, true) . ';',
            ...$methods,
            '}',
            '',
        ]);
    }

    /** @param array<string, mixed> $spec */
    private static function bodyValue(string $system, string $capability, string $field, array $spec): string
    {
        if (array_key_exists('from', $spec) === array_key_exists('value', $spec)) {
            throw new QuerySpecException(sprintf('outbound/%s.yaml %s: body field %s needs from or value', $system, $capability, $field), '0010-E4');
        }
        $type = (string) ($spec['type'] ?? 'string');
        if (array_key_exists('value', $spec)) {
            return var_export($spec['value'], true);
        }
        try {
            $php = Feel::compile(Feel::parse((string) $spec['from']), static function (string $id): string {
                if (!in_array($id, ['event', 'command'], true)) {
                    throw new FeelException(sprintf('"%s" is not a root: write event.<field> or command.<field>', $id));
                }

                return '$' . $id;
            })['php'];
        } catch (FeelException $e) {
            throw new QuerySpecException(sprintf('outbound/%s.yaml %s: %s: %s', $system, $capability, $field, $e->getMessage()), '0010-E4');
        }
        $cast = match ($type) {
            'integer' => '(int)',
            'number' => '(float)',
            'boolean' => '(bool)',
            default => '(string)',
        };

        return '(static fn (mixed $v): mixed => $v === null ? null : ' . $cast . ' $v)(' . $php . ')';
    }

    /**
     * @param array{name: string, delivery: string, handles: list<array{boundedContext: string, aggregate: string, event: string}>, calls: list<array{system: string, rule: string}>} $handler
     * @param array<string, array<string, mixed>> $outbound
     */
    private static function handler(string $ns, Model $model, array $handler, array $outbound): string
    {
        $types = [];
        foreach ($handler['handles'] as $ref) {
            $event = $model->aggregate($ref['boundedContext'], $ref['aggregate'])?->event($ref['event']);
            if ($event === null) {
                throw new QuerySpecException(sprintf('event handler %s: %s is not an event of the model', $handler['name'], $ref['event']), '0010-E4');
            }
            $types[] = $event->type;
        }
        $deps = [];
        $calls = [];
        foreach ($handler['calls'] as $effect) {
            $capabilities = array_keys((array) ($outbound[$effect['system']]['calls'] ?? []))
                ?: (array) ($model->externalSystems['catalog'][$effect['system']]['capabilities'] ?? []);
            $capability = self::handlerCall($capabilities, $effect['rule']);
            if ($capability === null) {
                throw new QuerySpecException(sprintf('event handler %s: cannot tell which call of %s its rule means', $handler['name'], $effect['system']), '0010-E2');
            }
            $prop = Str::camel($effect['system']);
            $deps[$prop] = '        private readonly ' . Str::studly($effect['system']) . 'Client $' . $prop . ',';
            $calls[] = '            fn () => $this->' . $prop . '->' . Str::camel($capability) . '($event),';
        }
        $delivery = $handler['delivery'];

        return implode("\n", [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $ns . '\\External;',
            '',
            'use ' . $ns . '\\Shared\\External\\ExternalCall;',
            'use ' . $ns . '\\Shared\\External\\HandlerDefinition;',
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
            '        return [' . implode(', ', array_map(static fn (string $t): string => var_export($t, true), $types)) . '];',
            '    }',
            '',
            '    public function deliversAtMostOnce(): bool',
            '    {',
            '        return ' . ($delivery === 'at-most-once' ? 'true' : 'false') . ';',
            '    }',
            '',
            '    public function handle(array $event): void',
            '    {',
            '        ExternalCall::runEffects([',
            ...$calls,
            '        ], ' . var_export($handler['name'], true) . ');',
            '    }',
            '}',
            '',
        ]);
    }

    /**
     * The capability an external-call runs: the system's only call, else the one its rule names.
     * Without wiring the catalog's capabilities stand in, so the call reaches the throwing stub.
     *
     * @param list<string> $calls
     */
    private static function handlerCall(array $calls, string $rule): ?string
    {
        if (count($calls) === 1) {
            return (string) $calls[0];
        }
        $named = array_values(array_filter($calls, static fn (string $c): bool => str_contains($rule, $c) || str_contains($rule, str_replace('-', ' ', $c))));

        return count($named) === 1 ? $named[0] : null;
    }

    /** @param array<string, mixed> $document */
    private static function hooks(string $ns, Model $model, string $system, array $document): string
    {
        $actions = [];
        foreach ((array) ($document['routes'] ?? []) as $name => $route) {
            $route = (array) $route;
            [$command, $payload] = self::routeCommand($model, $system, (string) $name, $route);
            $path = '/' . ltrim((string) ($route['path'] ?? ''), '/');
            if (!str_starts_with($path, '/hooks/' . $system . '/')) {
                throw new QuerySpecException(sprintf('inbound/%s.yaml %s: the path is not under /hooks/%s/', $system, $name, $system), '0010-E4');
            }
            $token = (array) ($route['token'] ?? []);
            $answer = (array) ($route['answer'] ?? []);
            $actions[] = '';
            $actions[] = '    #[Route(' . var_export($path, true) . ', name: ' . var_export('hooks_' . Str::snake($system) . '_' . Str::snake((string) $name), true) . ', methods: [\'POST\'])]';
            $actions[] = '    public function ' . Str::camel((string) $name) . '(Request $request): JsonResponse';
            $actions[] = '    {';
            $actions[] = '        return $this->receive(';
            $actions[] = '            $request,';
            $actions[] = '            ' . var_export((string) ($token['kind'] ?? 'hmac'), true) . ',';
            $actions[] = '            ' . var_export((string) ($token['env'] ?? ''), true) . ',';
            $actions[] = '            ' . var_export((string) ($token['header'] ?? 'Authorization'), true) . ',';
            $actions[] = '            ' . var_export('/' . $command->boundedContext . '/' . $command->name, true) . ',';
            $actions[] = '            static fn (array $body): array => ' . $payload . ',';
            $actions[] = '            ' . (int) ($answer['status'] ?? 200) . ',';
            $actions[] = '            ' . (($answer['idempotent'] ?? false) ? 'true' : 'false') . ',';
            $actions[] = '        );';
            $actions[] = '    }';
        }

        $template = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace __NS__\External;

        use __NS__\Shared\External\CallLog;
        use __NS__\Shared\External\Signature;
        use Symfony\Component\HttpFoundation\JsonResponse;
        use Symfony\Component\HttpFoundation\Request;
        use Symfony\Component\HttpKernel\Attribute\AsController;
        use Symfony\Component\HttpKernel\HttpKernelInterface;
        use Symfony\Component\Routing\Attribute\Route;

        /** The inbound routes of `__SYSTEM__` (proposal 0010): token first, then exactly one command. The outside never writes an event. */
        #[AsController]
        final class __CLASS__
        {
            public function __construct(
                private readonly HttpKernelInterface $kernel,
                private readonly CallLog $calls,
            ) {
            }
        __ACTIONS__

            /** @param \Closure(array<string, mixed>): array<string, mixed> $payload */
            private function receive(Request $request, string $kind, string $env, string $header, string $command, \Closure $payload, int $status, bool $idempotent): JsonResponse
            {
                $raw = (string) $request->getContent();
                if (!Signature::signatureOk($kind, $env, $request->headers->get($header), $raw)) {
                    return new JsonResponse(['error' => 'UNAUTHORIZED', 'message' => 'bad or missing token', 'details' => ['errorCode' => 'UNAUTHORIZED']], 401);
                }
                $body = json_decode($raw, true);
                if (!is_array($body) || array_is_list($body) && $body !== []) {
                    return new JsonResponse(['error' => 'INVALID_INPUT', 'message' => 'the body must be a JSON object', 'details' => ['errorCode' => 'INVALID_INPUT']], 400);
                }
                $fingerprint = hash('sha256', $request->getPathInfo() . "\n" . $raw);
                if ($idempotent && ($seen = $this->calls->seen($fingerprint)) !== null) {
                    return new JsonResponse($seen, $status);
                }
                $sub = Request::create($command, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($payload($body)));
                $answer = $this->kernel->handle($sub, HttpKernelInterface::SUB_REQUEST);
                $data = json_decode((string) $answer->getContent(), true);
                if ($answer->getStatusCode() >= 300) {
                    return new JsonResponse($data, $answer->getStatusCode());
                }
                $result = is_array($data) && is_string($data['id'] ?? null) ? ['id' => $data['id']] : [];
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
     * Every door of the domain for the console (0010 §4): per system its direction, which
     * capabilities have calls, which are stubs, and which routes are served.
     *
     * @param array{outbound: array<string, array<string, mixed>>, inbound: array<string, array<string, mixed>>} $wiring
     * @return list<array<string, mixed>>
     */
    public static function catalog(Model $model, array $wiring): array
    {
        $out = [];
        foreach ((array) ($model->externalSystems['catalog'] ?? []) as $system => $entry) {
            $calls = array_keys((array) ($wiring['outbound'][$system]['calls'] ?? []));
            $routes = [];
            foreach ((array) ($wiring['inbound'][$system]['routes'] ?? []) as $name => $route) {
                $routes[] = ['name' => (string) $name, 'capability' => (string) ($route['capability'] ?? ''), 'path' => (string) ($route['path'] ?? '')];
            }
            $routed = array_column($routes, 'capability');
            $out[] = [
                'name' => (string) $system,
                'direction' => $entry['direction'],
                'calls' => $calls,
                'stubs' => array_values(array_diff($entry['capabilities'], $calls, $routed)),
                'routes' => $routes,
            ];
        }

        return $out;
    }

    /** The handler names whose external calls run after the commit, each a subscription of its own. */
    public static function handlerNames(Model $model): array
    {
        $names = [];
        foreach ((array) ($model->externalSystems['handlers'] ?? []) as $handler) {
            if ($handler['calls'] !== []) {
                $names[] = (string) $handler['name'];
            }
        }

        return $names;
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

    private static function seconds(mixed $value): float
    {
        if ($value === null) {
            return 0.0;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(ms|s|m)?$/', trim((string) $value), $m) !== 1) {
            return 0.0;
        }

        return (float) $m[1] * match ($m[2] ?? 's') {
            'ms' => 0.001,
            'm' => 60.0,
            default => 1.0,
        };
    }

    private static function literal(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = var_export((string) $k, true) . ' => ' . self::literal($v);
            }

            return '[' . implode(', ', $parts) . ']';
        }

        return $value === null ? 'null' : var_export($value, true);
    }
}
