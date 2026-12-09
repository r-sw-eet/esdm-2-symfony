<?php

declare(strict_types=1);

namespace Esdm\Generator\Conformance;

use Symfony\Component\Yaml\Yaml;

/** The parts of the conformance runner that meet the outside: the outbound mock, the compose file, the wait for rest. */
final class ConformanceParts
{
    public const WEBHOOK_SECRET = 'c4-webhook-secret';
    public const CREDENTIAL = 'c4-credential';
    public const API_INTERNAL = 8000;
    public const MOCK_INTERNAL = 9000;

    /** Equal reads end the wait; an empty list has to stay empty longer, since its row may still be on the way. */
    private const REPEATS = 2;
    private const REPEATS_WHILE_EMPTY = 10;

    /** The outbound mock (0010): the first call of a capability answers 500, later ones 200. */
    public const MOCK_SOURCE = <<<'PHP'
        <?php
        $routes = json_decode((string) getenv('MOCK_ROUTES'), true) ?: [];
        $state = getenv('MOCK_STATE') ?: '/tmp/c4mock.json';
        $calls = is_file($state) ? json_decode((string) file_get_contents($state), true) : [];
        $path = preg_replace('#^mock/#', '', trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
        [$system, $rest] = array_pad(explode('/', $path, 2), 2, '');
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && $rest === 'calls') {
            $seen = array_values(array_filter($calls, fn ($c) => $c['system'] === $system));
            usort($seen, fn ($a, $b) => $b['order'] <=> $a['order']);
            echo json_encode(['capability' => $seen[0]['capability'] ?? null, 'attempts' => $seen[0]['attempts'] ?? 0]);
            return;
        }
        $capability = null;
        foreach ($routes[$system] ?? [] as $r) {
            if ($r['method'] === $_SERVER['REQUEST_METHOD'] && trim($r['path'], '/') === $rest) {
                $capability = $r['capability'];
            }
        }
        if ($capability === null) {
            http_response_code(404);
            echo '{}';
            return;
        }
        $key = "$system $capability";
        $calls[$key] ??= ['system' => $system, 'capability' => $capability, 'attempts' => 0, 'order' => 0];
        $calls[$key]['attempts']++;
        $calls[$key]['order'] = array_sum(array_column($calls, 'attempts'));
        file_put_contents($state, json_encode($calls));
        http_response_code($calls[$key]['attempts'] === 1 ? 500 : 200);
        echo json_encode(['ok' => $calls[$key]['attempts'] > 1]);

        PHP;

    /**
     * @param string $dir the folder with `outbound` and `inbound`
     * @return array{outbound: list<array<string, mixed>>, inbound: list<array<string, mixed>>}
     */
    public static function wiring(string $dir): array
    {
        $read = static fn (string $side): array => array_map(
            static fn (string $file): array => (array) Yaml::parseFile($file) + ['system' => basename($file, '.yaml')],
            glob("{$dir}/{$side}/*.yaml") ?: [],
        );

        return ['outbound' => $read('outbound'), 'inbound' => $read('inbound')];
    }

    /**
     * @param array{outbound: list<array<string, mixed>>, inbound: list<array<string, mixed>>} $wiring
     * @return array<string, list<array{method: string, path: string, capability: string}>> by system, for the mock
     */
    public static function outboundRoutes(array $wiring): array
    {
        $routes = [];
        foreach ($wiring['outbound'] as $doc) {
            foreach ((array) ($doc['calls'] ?? []) as $capability => $call) {
                $routes[(string) $doc['system']][] = ['method' => strtoupper((string) ($call['method'] ?? 'POST')), 'path' => (string) ($call['path'] ?? '/'), 'capability' => (string) $capability];
            }
        }

        return $routes;
    }

    /** The header an inbound route checks (0010). @param array{outbound: list<array<string, mixed>>, inbound: list<array<string, mixed>>} $wiring */
    public static function signatureHeader(array $wiring, string $path): string
    {
        foreach ($wiring['inbound'] as $doc) {
            foreach ((array) ($doc['routes'] ?? []) as $route) {
                if (trim((string) ($route['path'] ?? ''), '/') === trim($path, '/')) {
                    return (string) ($route['token']['header'] ?? 'Authorization');
                }
            }
        }

        return 'X-Signature';
    }

    /** A YAML value as arrays, but an empty map stays an object: a body sends `{}` and not `[]`. */
    public static function mapsKept(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
            if ($value === []) {
                return new \stdClass();
            }
        }

        return is_array($value) ? array_map(self::mapsKept(...), $value) : $value;
    }

    /**
     * Both compose files of an app as one, as `docker compose` reads them for local work.
     *
     * @return array<string, mixed>
     */
    public static function merged(string $dir, string $project): array
    {
        $command = 'docker compose -p ' . escapeshellarg($project);
        foreach (['compose.yaml', 'compose.override.yaml'] as $file) {
            $command .= ' -f ' . escapeshellarg($dir . '/' . $file);
        }
        exec($command . ' config --format json', $out, $code);

        return $code === 0
            ? self::withoutEmpty(json_decode(implode("\n", $out), true, 512, JSON_THROW_ON_ERROR))
            : throw new \RuntimeException("docker compose cannot read the files of $dir");
    }

    /**
     * The compose file a run boots: of the app only the api has a port, and both roles call the mock.
     *
     * @param array<string, mixed> $compose both files of the app, see `merged`
     * @param array{api: int, mock: int} $ports
     * @param array{outbound: list<array<string, mixed>>, inbound: list<array<string, mixed>>}|null $wiring
     * @return array<string, mixed>
     */
    public static function runCompose(array $compose, array $ports, ?array $wiring, string $mockFile): array
    {
        foreach (array_keys($compose['services']) as $name) {
            unset($compose['services'][$name]['ports']);
        }
        $compose['services']['api']['ports'] = ["127.0.0.1:{$ports['api']}:" . self::API_INTERNAL];
        if ($wiring === null) {
            return $compose;
        }
        // outbound calls run in the worker, inbound tokens are checked in the api
        foreach (['api', 'worker'] as $role) {
            $compose['services'][$role]['environment'] = self::mockEnv($wiring) + $compose['services'][$role]['environment'];
        }
        $compose['services']['mock'] = [
            'image' => 'php:8.3-cli',
            'command' => ['php', '-S', '0.0.0.0:' . self::MOCK_INTERNAL, '/c4/c4mock.php'],
            'environment' => ['MOCK_ROUTES' => json_encode(self::outboundRoutes($wiring), JSON_THROW_ON_ERROR)],
            'volumes' => [$mockFile . ':/c4/c4mock.php:ro'],
            'ports' => ["127.0.0.1:{$ports['mock']}:" . self::MOCK_INTERNAL],
        ];

        return $compose;
    }

    /**
     * Reads the checkpoints until they settle; `settled` is false when the time ran out first.
     *
     * @template R of array{body: mixed}
     * @param \Closure(): list<R> $read
     * @return array{records: list<R>, settled: bool}
     */
    public static function converge(\Closure $read, int $everyMs = 1000, int $timeoutMs = 90_000): array
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        $last = null;
        $repeats = 0;
        while (true) {
            $records = $read();
            $snapshot = ConformanceRules::canonical(array_map(static fn (array $r): object => (object) $r, $records));
            $repeats = $snapshot === $last ? $repeats + 1 : 0;
            $last = $snapshot;
            $empty = array_filter($records, static fn (array $r): bool => self::isEmptyList($r['body'])) !== [];
            if ($repeats >= ($empty ? self::REPEATS_WHILE_EMPTY : self::REPEATS)) {
                return ['records' => $records, 'settled' => true];
            }
            if (microtime(true) > $deadline) {
                return ['records' => $records, 'settled' => false];
            }
            usleep($everyMs * 1000);
        }
    }

    /**
     * Compose prints `{}` where nothing is set, which an array cannot tell from a list.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function withoutEmpty(array $value): array
    {
        return array_map(static fn (mixed $v): mixed => is_array($v) ? self::withoutEmpty($v) : $v, array_filter($value, static fn (mixed $v): bool => $v !== []));
    }

    private static function isEmptyList(mixed $body): bool
    {
        return $body === [] || ($body instanceof \stdClass && ($body->items ?? null) === []);
    }

    /**
     * @param array{outbound: list<array<string, mixed>>, inbound: list<array<string, mixed>>} $wiring
     * @return array<string, string>
     */
    private static function mockEnv(array $wiring): array
    {
        $env = [];
        foreach ($wiring['outbound'] as $doc) {
            $url = 'http://mock:' . self::MOCK_INTERNAL . '/' . $doc['system'];
            $env[strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '_', (string) $doc['system'])) . '_BASE_URL'] = $url;
            if (preg_match('/^\$\{([A-Z0-9_]+)\}$/D', (string) ($doc['base-url'] ?? ''), $declared) === 1) {
                $env[$declared[1]] = $url;
            }
            if (isset($doc['auth']['env'])) {
                $env[(string) $doc['auth']['env']] = self::CREDENTIAL;
            }
        }
        foreach ($wiring['inbound'] as $doc) {
            foreach ((array) ($doc['routes'] ?? []) as $route) {
                if (isset($route['token']['env'])) {
                    $env[(string) $route['token']['env']] = self::WEBHOOK_SECRET;
                }
            }
        }

        return $env;
    }
}
