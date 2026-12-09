<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use App\Shared\Values\Values;
use Esdm\Generator\Feel\Checker;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\CommandRef;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\EventRef;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Model;

/**
 * The rules of proposal 0010 over the catalog, the event handlers and the wiring files, and what they are once they hold.
 *
 * @phpstan-import-type CompiledRule from NamedRules
 * @phpstan-type Node array<string, mixed>
 * @phpstan-type Value array{type: string, from: ?Node, value: mixed}
 * @phpstan-type Call array{method: string, path: string, params: array<string, Value>, body: array<string, Value>, times: int, backoff: float, log: bool}
 * @phpstan-type System array{base: string, env: string, auth: ?array{kind: string, env: string, header: string}, calls: array<string, Call>, stubs: list<string>}
 * @phpstan-type Route array{name: string, system: string, capability: string, path: string, token: array{kind: string, env: string, header: string}, payload: array<string, Node>, aggregate: Aggregate, command: Command, status: int, idempotent: bool}
 * @phpstan-type Handler array{name: string, types: list<string>, calls: list<array{system: string, capability: string}>, constraints: list<CompiledRule>}
 * @phpstan-type Plan array{systems: array<string, System>, routes: list<Route>, handlers: list<Handler>, env: list<string>}
 */
final class Wiring
{
    private const KEYS = [
        'outbound' => ['system', 'description', 'base-url', 'auth', 'calls'],
        'auth' => ['kind', 'env', 'header'],
        'call' => ['description', 'method', 'path', 'params', 'body', 'retry', 'response'],
        'value' => ['type', 'from', 'value'],
        'retry' => ['times', 'backoff'],
        'response' => ['log'],
        'inbound' => ['system', 'description', 'routes'],
        'route' => ['description', 'capability', 'path', 'token', 'payload', 'command', 'answer'],
        'token' => ['kind', 'env', 'header'],
        'command' => ['boundedContext', 'aggregate', 'dynamicConsistencyBoundary', 'name'],
        'answer' => ['status', 'idempotent'],
    ];
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];
    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];
    private const SECRET = '~^(sk|pk|rk|xkey|key|tok)[-_]|^[A-Za-z0-9+/]{32,}={0,2}$~Di';

    /** @var array<string, array{direction: string, category: ?string, capabilities: list<string>}> */
    private readonly array $catalog;

    /** @var array<string, true> */
    private array $env = [];

    private function __construct(private readonly Model $model, private readonly Findings $findings)
    {
        $this->catalog = $model->externalSystems['catalog'];
    }

    /** @return Plan */
    public static function plan(Model $model, Findings $findings = new Findings()): array
    {
        $findings->add($model->wiring->findings);

        return (new self($model, $findings))->resolved();
    }

    /** @return Plan */
    private function resolved(): array
    {
        [$handlers, $scopes] = $this->handlers();
        $systems = $routes = [];
        foreach ($this->model->wiring->outbound as $name => $document) {
            if ($this->knows('outbound', (string) $name)) {
                $systems[$name] = $this->outbound((string) $name, $document, $scopes);
            }
        }
        foreach ($this->model->wiring->inbound as $name => $document) {
            if ($this->knows('inbound', (string) $name)) {
                $this->keys(sprintf('inbound/%s.yaml', $name), $document, 'inbound');
                foreach (self::record($document['routes'] ?? null) as $route => $raw) {
                    $routes[] = $this->route((string) $name, (string) $route, self::record($raw));
                }
            }
        }
        $routes = array_values(array_filter($routes));
        foreach ($this->catalog as $name => $entry) {
            $routed = array_column(array_filter($routes, static fn (array $r): bool => $r['system'] === (string) $name), 'capability');
            $stubs = array_values(array_diff($entry['capabilities'], array_keys($systems[$name]['calls'] ?? []), $routed));
            foreach ($stubs as $stub) {
                $this->warn('W1', sprintf('external system "%s"', $name), '"%s" has no call and no route, so it is a stub', $stub);
            }
            if (isset($systems[$name])) {
                $systems[$name]['stubs'] = $stubs;
            } elseif ($entry['direction'] !== 'inbound' && $stubs !== []) {
                $systems[$name] = ['base' => '', 'env' => '', 'auth' => null, 'calls' => [], 'stubs' => $stubs];
            }
        }
        ksort($this->env, SORT_STRING);

        return ['systems' => $systems, 'routes' => $routes, 'handlers' => $handlers, 'env' => array_keys($this->env)];
    }

    private function fail(string $code, string $where, string $message, string ...$names): void
    {
        $this->findings->error(sprintf('0010 %s: %s: %s', $code, $where, sprintf($message, ...$names)));
    }

    private function warn(string $code, string $where, string $message, string ...$names): void
    {
        $this->findings->warning(sprintf('0010 %s: %s: %s', $code, $where, sprintf($message, ...$names)));
    }

    /** @return array<string, mixed> */
    private static function record(mixed $value): array
    {
        return $value instanceof \stdClass || (is_array($value) && !array_is_list($value)) ? (array) $value : [];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : ($value === null ? '' : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $raw */
    private function keys(string $where, array $raw, string $kind): void
    {
        foreach (array_diff(array_map(strval(...), array_keys($raw)), self::KEYS[$kind]) as $key) {
            $this->fail('E10', $where, 'unknown key "%s"', $key);
        }
    }

    private function env(string $where, mixed $name): string
    {
        if ($name === null) {
            $this->fail('E7', $where, 'env is missing');

            return '';
        }
        $text = self::text($name);
        if (strlen($text) > 40 || preg_match(self::SECRET, $text) === 1 || preg_match('/^[A-Z][A-Z0-9_]*$/D', $text) !== 1) {
            $this->fail('E3', $where, 'env holds %s..., which looks like a value, not an env var name', mb_substr($text, 0, 6, 'UTF-8'));

            return '';
        }
        $this->env[$text] = true;

        return $text;
    }

    /** Whether the catalog has the system of a file; its direction must allow the side. */
    private function knows(string $side, string $name): bool
    {
        $where = sprintf('%s/%s.yaml', $side, $name);
        $entry = $this->catalog[$name] ?? null;
        if ($entry === null) {
            $this->fail('E1', $where, '"%s" is not an external-system of the catalog', $name);

            return false;
        }
        if (!in_array($entry['direction'], [$side, 'bidirectional'], true)) {
            $this->fail('E1', $where, '"%s" is %s, so it has no %s side', $name, $entry['direction'], $side);
        }

        return true;
    }

    /**
     * @param array<string, array<string, mixed>> $scope
     * @return array<string, Value>
     */
    private function values(string $where, mixed $raw, array $scope): array
    {
        $out = [];
        foreach (self::record($raw) as $name => $entry) {
            $at = $where . '.' . $name;
            $entry = self::record($entry);
            $this->keys($at, $entry, 'value');
            $type = self::text($entry['type'] ?? 'string');
            if (!in_array($type, self::TYPES, true)) {
                $this->fail('E7', $at, 'the type "%s" is not known', $type);
                continue;
            }
            if (array_key_exists('from', $entry) === array_key_exists('value', $entry)) {
                $this->fail('E8', $at, 'it needs either from or value');
                continue;
            }
            if (array_key_exists('value', $entry)) {
                $issues = [];
                Values::judge(['type' => $type], $entry['value'], [], $issues);
                if ($entry['value'] !== null && $issues !== []) {
                    $this->fail('E8', $at, 'the value %s is not of the type "%s"', (string) json_encode($entry['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $type);
                }
                $out[$name] = ['type' => $type, 'from' => null, 'value' => $entry['value']];
                continue;
            }
            [$node, $errors] = Feel::read(self::text($entry['from']), $scope);
            foreach ($errors as $error) {
                $this->fail('E8', $at, '%s', $error);
            }
            $out[$name] = ['type' => $type, 'from' => $node, 'value' => null];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, list<array<string, array<string, mixed>>>> $scopes
     * @return System
     */
    private function outbound(string $name, array $document, array $scopes): array
    {
        $where = sprintf('outbound/%s.yaml', $name);
        $this->keys($where, $document, 'outbound');
        $auth = null;
        if (($document['auth'] ?? 'none') !== 'none') {
            $raw = self::record($document['auth']);
            $at = $where . ' auth';
            $this->keys($at, $raw, 'auth');
            $kind = self::text($raw['kind'] ?? null);
            if (!in_array($kind, ['bearer', 'basic', 'header'], true)) {
                $this->fail('E7', $at, 'the kind "%s" is not bearer, basic or header', $kind);
            }
            if ($kind === 'header' && !isset($raw['header'])) {
                $this->fail('E7', $at, 'the kind header needs the name of the header');
            }
            $auth = ['kind' => $kind, 'env' => $this->env($at, $raw['env'] ?? null), 'header' => self::text($raw['header'] ?? null)];
        }
        $base = self::text($document['base-url'] ?? null);
        $named = preg_match('/^\$\{([A-Z][A-Z0-9_]*)\}$/D', $base, $m) === 1;
        if (!$named && preg_match('~^https?://~', $base) !== 1) {
            $this->fail('E7', $where, 'the base-url "%s" is neither an absolute URL nor ${ENV_NAME}', $base);
        }
        $env = $named ? $m[1] : preg_replace('/[^A-Z0-9]/', '_', strtoupper($name)) . '_BASE_URL';
        $this->env[$env] = true;

        $calls = [];
        foreach (self::record($document['calls'] ?? null) as $capability => $raw) {
            $at = $where . ' ' . $capability;
            if (!in_array((string) $capability, $this->catalog[$name]['capabilities'], true)) {
                $this->fail('E2', $at, '"%s" is no capability of "%s"', (string) $capability, $name);
            }
            $used = $scopes[$name . '/' . $capability] ?? null;
            if ($used === null) {
                $this->warn('W5', $at, 'no event handler makes this call');
            }
            $scope = $used === null ? ['event' => Type::ANY, 'command' => Type::ANY] : ['event' => ['is' => 'object', 'of' => Type::common($used)]];
            $calls[$capability] = $this->call($at, self::record($raw), $scope);
        }

        return ['base' => $named ? '' : $base, 'env' => $env, 'auth' => $auth, 'calls' => $calls, 'stubs' => []];
    }

    /**
     * @param array<string, mixed> $call
     * @param array<string, array<string, mixed>> $scope
     * @return Call
     */
    private function call(string $at, array $call, array $scope): array
    {
        $this->keys($at, $call, 'call');
        $method = strtoupper(self::text($call['method'] ?? 'POST'));
        if (!in_array($method, self::METHODS, true)) {
            $this->fail('E7', $at, 'the method "%s" is not known', $method);
        }
        $path = self::text($call['path'] ?? '/');
        if (!str_starts_with($path, '/')) {
            $this->fail('E7', $at, 'the path "%s" does not begin with a slash', $path);
        }
        preg_match_all('/\{([^{}]*)\}/', $path, $holes);
        $given = array_map(strval(...), array_keys(self::record($call['params'] ?? null)));
        foreach (array_unique(array_diff($holes[1], $given)) as $hole) {
            $this->fail('E8', $at, 'the path has the hole "{%s}" without an entry in params', $hole);
        }
        foreach (array_diff($given, $holes[1]) as $param) {
            $this->fail('E8', $at, 'params has "%s", the path has no such hole', $param);
        }
        $body = $this->values($at . ' body', $call['body'] ?? null, $scope);
        if ($body !== [] && in_array($method, ['GET', 'HEAD'], true)) {
            $this->fail('E7', $at, '%s has no body', $method);
        }
        if (!isset($call['retry'])) {
            $this->warn('W2', $at, 'no retry, one attempt only');
        }
        $retry = self::record($call['retry'] ?? null);
        $this->keys($at . ' retry', $retry, 'retry');
        $times = $retry['times'] ?? 1;
        if (!is_int($times) || $times < 1) {
            $this->fail('E7', $at . ' retry', 'times is "%s", not a whole number from 1', self::text($times));
        }
        $backoff = self::seconds(self::text($retry['backoff'] ?? '0'));
        if ($backoff === null) {
            $this->fail('E7', $at . ' retry', 'the backoff "%s" is not like 500ms, 2s or 1m', self::text($retry['backoff']));
        }
        $response = self::record($call['response'] ?? null);
        $this->keys($at . ' response', $response, 'response');
        $log = $response['log'] ?? false;
        if (!is_bool($log)) {
            $this->fail('E7', $at . ' response', 'log is "%s", not true or false', self::text($log));
        }

        return [
            'method' => $method,
            'path' => $path,
            'params' => $this->values($at . ' params', $call['params'] ?? null, $scope),
            'body' => $body,
            'times' => is_int($times) ? $times : 1,
            'backoff' => $backoff ?? 0.0,
            'log' => $log === true,
        ];
    }

    /** Seconds of `2s`, `500ms` or `1m`; null for anything else. */
    private static function seconds(string $text): ?float
    {
        if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*(ms|s|m)?\s*$/D', $text, $m) !== 1) {
            return null;
        }

        return (float) $m[1] * ['ms' => 0.001, 's' => 1.0, 'm' => 60.0][$m[2] ?? 's'];
    }

    /**
     * @param array<string, mixed> $route
     * @return ?Route
     */
    private function route(string $system, string $name, array $route): ?array
    {
        $at = sprintf('inbound/%s.yaml %s', $system, $name);
        $this->keys($at, $route, 'route');
        $capability = self::text($route['capability'] ?? null);
        if (!in_array($capability, $this->catalog[$system]['capabilities'], true)) {
            $this->fail('E2', $at, '"%s" is no capability of "%s"', $capability, $system);
        }
        $token = self::record($route['token'] ?? null);
        $this->keys($at . ' token', $token, 'token');
        $kind = self::text($token['kind'] ?? null);
        if (!in_array($kind, ['hmac', 'bearer'], true)) {
            $this->fail('E7', $at, 'the token kind "%s" is not hmac or bearer', $kind);
        }
        $env = $this->env($at . ' token', $token['env'] ?? null);
        if ($kind === 'hmac' && !isset($token['header'])) {
            $this->fail('E7', $at, 'an hmac token needs the name of its header');
        }
        $path = self::text($route['path'] ?? null);
        if (!str_starts_with($path, sprintf('/hooks/%s/', $system))) {
            $this->fail('E7', $at, 'the path "%s" does not sit under /hooks/%s/', $path, $system);
        }
        $answer = self::record($route['answer'] ?? null);
        $this->keys($at . ' answer', $answer, 'answer');
        $status = $answer['status'] ?? 200;
        if (!is_int($status) || $status < 200 || $status > 299) {
            $this->fail('E7', $at, 'the answer status "%s" is not from 200 to 299', self::text($status));
        }
        $idempotent = $answer['idempotent'] ?? false;
        if (!is_bool($idempotent)) {
            $this->fail('E7', $at, 'idempotent is "%s", not true or false', self::text($idempotent));
        }
        if ($idempotent !== true) {
            $this->warn('W3', $at, 'it answers idempotent: false, so a repeated call sends the command again');
        }
        $target = $this->target($at, self::record($route['command'] ?? null));
        if ($target === null) {
            return null;
        }

        return [
            'name' => $name,
            'system' => $system,
            'capability' => $capability,
            'path' => $path,
            'token' => ['kind' => $kind, 'env' => $env, 'header' => self::text($token['header'] ?? 'Authorization')],
            'payload' => $this->payload($at, self::text($route['payload'] ?? null), $target[1]),
            'aggregate' => $target[0],
            'command' => $target[1],
            'status' => is_int($status) ? $status : 200,
            'idempotent' => $idempotent === true,
        ];
    }

    /**
     * @param array<string, mixed> $ref
     * @return ?array{Aggregate, Command}
     */
    private function target(string $at, array $ref): ?array
    {
        $this->keys($at . ' command', $ref, 'command');
        $context = self::text($ref['boundedContext'] ?? null);
        $name = self::text($ref['name'] ?? null);
        foreach ($this->model->boundedContexts as $candidate) {
            if ($candidate->name === $context && in_array($name, array_column($candidate->queries, 'name'), true)) {
                $this->fail('E6', $at, '"%s" is a query, not a command', $name);

                return null;
            }
        }
        $boundary = $ref['dynamicConsistencyBoundary'] ?? null;
        $target = $this->model->command(new CommandRef($context, self::text($ref['aggregate'] ?? $context), $name, $boundary === null ? null : self::text($boundary)));
        if ($target === null) {
            $this->fail('E4', $at, '"%s" is no command of the model', $name);
        }

        return $target;
    }

    /** @return array<string, Node> */
    private function payload(string $at, string $text, Command $command): array
    {
        try {
            $payload = Feel::parseContext($text);
        } catch (FeelException $e) {
            $this->fail('E4', $at, 'payload: %s', $e->getMessage());

            return [];
        }
        foreach ($payload as $name => &$node) {
            $field = $command->data->field((string) $name);
            if ($field === null) {
                $this->fail('E4', $at, 'the payload has "%s", which "%s" does not declare', (string) $name, $command->name);
            }
            // the body of a foreign system has no schema, so every name of it is open
            foreach (Checker::check($node, ['*' => Type::ANY], $field === null ? 'value' : Type::ofSchema($field->schema)) as $error) {
                $this->fail('E4', $at, 'payload %s: %s', (string) $name, $error);
            }
        }
        unset($node);
        foreach ($command->data as $field) {
            if ($field->required && !$field->hasDefault && !isset($payload[$field->name])) {
                $this->fail('E4', $at, 'the payload misses "%s", which "%s" requires', $field->name, $command->name);
            }
        }

        return $payload;
    }

    /** What an external-call side effect runs: the only call of the system, else the one its rule names. */
    private function effectCall(string $where, string $system, string $rule): ?string
    {
        if (!isset($this->catalog[$system])) {
            $this->fail('E9', $where, '"%s" is not an external-system of the catalog', $system);

            return null;
        }
        $wired = array_map(strval(...), array_keys(self::record($this->model->wiring->outbound[$system]['calls'] ?? null)));
        $calls = $wired !== [] ? $wired : $this->catalog[$system]['capabilities'];
        if (count($calls) !== 1) {
            $calls = array_values(array_filter($calls, static fn (string $c): bool => str_contains($rule, $c) || str_contains($rule, str_replace('-', ' ', $c))));
        }
        if (count($calls) !== 1) {
            $this->fail('E9', $where, 'its rule does not tell which call of "%s" it makes', $system);

            return null;
        }

        return $calls[0];
    }

    /** @return array{list<Handler>, array<string, list<array<string, array<string, mixed>>>>} and per call the events it is made for */
    private function handlers(): array
    {
        $handlers = $scopes = [];
        foreach ($this->model->externalSystems['handlers'] as $handler) {
            $where = sprintf('event handler "%s"', $handler['name']);
            $events = array_values(array_filter(array_map(function (EventRef $ref) use ($where): ?Event {
                $event = $this->model->event($ref);
                if ($event === null) {
                    $this->fail('E9', $where, 'the event "%s" does not exist', $ref->event);
                }

                return $event;
            }, $handler['handles'])));
            $fields = array_map(static fn (Event $event): array => Type::scopeOf($event->data), $events);
            $calls = [];
            foreach ($handler['effects'] as $effect) {
                if ($effect['type'] !== 'external-call') {
                    $this->warn('W4', $where, 'the side effect "%s" of type other is not compiled', $effect['rule']);
                    continue;
                }
                $capability = $this->effectCall($where, $effect['system'], $effect['rule']);
                if ($capability !== null) {
                    $calls[] = ['system' => $effect['system'], 'capability' => $capability];
                    $key = $effect['system'] . '/' . $capability;
                    $scopes[$key] = [...($scopes[$key] ?? []), ...$fields];
                }
            }
            $constraints = NamedRules::compiled($where, 'constraint', $handler['constraints'], $fields, $this->findings);
            if ($calls !== []) {
                $handlers[] = [
                    'name' => $handler['name'],
                    'types' => array_map(static fn (Event $event): string => $event->type, $events),
                    'calls' => $calls,
                    'constraints' => $constraints,
                ];
            }
        }

        return [$handlers, $scopes];
    }
}
