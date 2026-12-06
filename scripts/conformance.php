<?php

declare(strict_types=1);

/**
 * C4 conformance runner for the symfony targets — implements the runner contract in
 * ../esdm-extensions/conformance/README.md. This is the ORACLE runner: `--record`
 * rewrites the golden observation files (review those diffs like spec changes).
 *
 * Usage: php scripts/conformance.php <app> [--keep] [--skip-gen] [--record] [--only=<target>]
 */

use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../vendor/autoload.php';

const TARGETS = [
    'symfony' => ['target' => 'symfony-postgres', 'slug' => 'symfony', 'port' => 18120, 'mock' => 18124],
    'symfony-esdb' => ['target' => 'symfony-eventsourcingdb', 'slug' => 'symfony-esdb', 'port' => 18121, 'mock' => 18125],
];
const API_INTERNAL = 8000;
const MOCK_INTERNAL = 9000;
const WEBHOOK_SECRET = 'c4-webhook-secret';
const READY_TIMEOUT = 600;
const CONVERGE_TIMEOUT = 90;

$repo = dirname(__DIR__);
$ws = dirname($repo);
$ext = $ws . '/esdm-extensions/conformance';
$work = $repo . '/.c4work';

function say(string $msg): void
{
    fwrite(STDOUT, '[c4:esdm-2-symfony] ' . $msg . "\n");
}

function sh(string $cmd, ?string $cwd = null): void
{
    $prefix = $cwd !== null ? 'cd ' . escapeshellarg($cwd) . ' && ' : '';
    exec($prefix . $cmd . ' 2>&1', $out, $code);
    if ($code !== 0) {
        throw new RuntimeException("command failed ($code): $cmd\n" . implode("\n", array_slice($out, -8)));
    }
}

/**
 * @param array<string, string> $headers
 * @return array{0: int, 1: mixed}
 */
function http(int $port, string $method, string $path, ?array $body = null, array $headers = []): array
{
    // Plain streams - the host PHP has neither curl nor mbstring.
    $lines = "Content-Type: application/json\r\n";
    foreach ($headers as $name => $value) {
        $lines .= "$name: $value\r\n";
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => $lines,
        'content' => $body !== null ? json_encode($body) : '',
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents("http://127.0.0.1:$port/$path", false, $ctx);
    if ($raw === false) {
        throw new RuntimeException("no response from :$port/$path");
    }
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    $parsed = json_decode($raw, true);
    return [$status, json_last_error() === JSON_ERROR_NONE ? $parsed : $raw];
}

/** The rows of a query answer: the 0008 envelope's `items`, or a bare list. */
function rowsOf(mixed $resp): array
{
    if (is_array($resp) && array_is_list($resp)) {
        return $resp;
    }

    return is_array($resp) && is_array($resp['items'] ?? null) ? $resp['items'] : [];
}

function resolvePlaceholders(mixed $value, array $captures): mixed
{
    if (is_string($value)) {
        foreach ($captures as $k => $v) {
            $value = str_replace('$' . $k, $v, $value);
        }
        return $value;
    }
    if (is_array($value)) {
        return array_map(fn ($v) => resolvePlaceholders($v, $captures), $value);
    }
    return $value;
}

function canonical(mixed $value): string
{
    if (is_array($value)) {
        if (array_is_list($value)) {
            $value = array_map(canonical(...), $value);
            return '[' . implode(',', $value) . ']';
        }
        ksort($value);
        $parts = [];
        foreach ($value as $k => $v) {
            $parts[] = json_encode((string) $k) . ':' . canonical($v);
        }
        return '{' . implode(',', $parts) . '}';
    }
    $json = json_encode($value);

    return $json === false ? 'null' : $json;  // json_encode(0) is the FALSY string "0"
}

function camelKeys(string $key): string
{
    return preg_replace_callback('/_([a-z0-9])/', fn ($m) => strtoupper($m[1]), $key);
}

function canonEvent(string $name): string
{
    $parts = explode('.', $name);
    return strtolower(str_replace('_', '-', end($parts)));
}

function normalizeValue(mixed $value, array $idmap): mixed
{
    if (is_string($value)) {
        return $idmap[$value] ?? $value;
    }
    if (is_array($value)) {
        if (array_is_list($value)) {
            return array_map(fn ($v) => normalizeValue($v, $idmap), $value);
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[camelKeys((string) $k)] = normalizeValue($v, $idmap);
        }
        return $out;
    }
    return $value;
}

function sortRows(array $rows): array
{
    usort($rows, fn ($a, $b) => canonical($a) <=> canonical($b));
    return array_values($rows);
}

function runSteps(int $port, array $steps): array
{
    $captures = [];
    $out = [];
    foreach ($steps as $step) {
        if (isset($step['get'])) {
            $deadline = time() + ($step['poll_timeout'] ?? 45);
            do {
                [$status, $resp] = http($port, 'GET', (string) resolvePlaceholders($step['get'], $captures));
                $found = rowsOf($resp);
                $ok = count($found) >= ($step['min_rows'] ?? 1);
            } while (($step['poll'] ?? false) && !$ok && time() <= $deadline && !usleep(1000000));
            if (isset($step['capture']) && $found !== []) {
                $field = $step['capture_field'] ?? 'id';
                $rows = sortRows(array_filter($found, is_array(...)));
                $fresh = array_values(array_filter($rows, fn ($r) => !in_array($r[$field] ?? null, $captures, true)));
                $val = ($fresh ?: $rows)[0][$field] ?? null;
                if (is_string($val)) {
                    $captures[$step['capture']] = $val;
                }
            }
            $out[] = ['step' => $step['name'], 'endpoint' => 'GET ' . $step['get'], 'status' => $status, 'body' => $resp];
            continue;
        }
        $body = resolvePlaceholders($step['body'] ?? null, $captures);
        [$status, $resp] = http($port, 'POST', $step['post'], $body);
        // an uncaptured minted id is masked under the step's name, as the oracle runner does
        if (is_array($resp) && is_string($resp['id'] ?? null)) {
            if (isset($step['capture'])) {
                $captures[$step['capture']] = $resp['id'];
            } elseif (!in_array($resp['id'], $captures, true)) {
                $captures[$step['name']] = $resp['id'];
            }
        }
        $out[] = ['step' => $step['name'], 'endpoint' => 'POST ' . $step['post'], 'status' => $status, 'body' => $resp];
    }
    return [$out, $captures];
}

function readCheckpoints(int $port, array $checkpoints, array $captures, ?int $mockPort = null): array
{
    $out = [];
    foreach ($checkpoints as $cp) {
        $path = (string) resolvePlaceholders($cp['get'], $captures);
        [$status, $resp] = str_starts_with($path, 'mock/') && $mockPort !== null
            ? http($mockPort, 'GET', substr($path, 5))
            : http($port, 'GET', $path);
        $out[] = ['checkpoint' => $cp['name'], 'endpoint' => 'GET ' . $cp['get'], 'status' => $status, 'body' => $resp];
    }
    return $out;
}

function converge(int $port, array $checkpoints, array $captures, ?int $mockPort = null): array
{
    $stable = 0;
    $last = null;
    $deadline = time() + CONVERGE_TIMEOUT;
    while (time() < $deadline) {
        $snap = canonical(readCheckpoints($port, $checkpoints, $captures, $mockPort));
        if ($snap === $last) {
            if (++$stable >= 2) {
                return readCheckpoints($port, $checkpoints, $captures, $mockPort);
            }
        } else {
            $stable = 0;
            $last = $snap;
        }
        sleep(1);
    }
    say('WARN: checkpoints did not stabilize in ' . CONVERGE_TIMEOUT . 's');
    return readCheckpoints($port, $checkpoints, $captures, $mockPort);
}

/** The scenario's own expectation of a checkpoint (expect / contains / count), if it has one. */
function satisfied(array $cp, int $status, mixed $body): bool
{
    if (array_key_exists('expect', $cp)) {
        if (is_int($cp['expect'])) {
            return $status === $cp['expect'];
        }
        foreach ((array) $cp['expect'] as $k => $v) {
            if (!is_array($body) || ($body[$k] ?? null) !== $v) {
                return false;
            }
        }
        return true;
    }
    if (array_key_exists('contains', $cp)) {
        return str_contains((string) json_encode($body), (string) $cp['contains']);
    }
    if (array_key_exists('count', $cp)) {
        return is_array($body) && array_is_list($body) && count($body) === $cp['count'];
    }
    return true;
}

/** The header an inbound route checks, from the scenario's wiring files (0010). */
function signatureHeader(string $ws, array $scenario, string $path): string
{
    foreach (glob("$ws/" . ($scenario['wiring'] ?? '-') . '/inbound/*.yaml') ?: [] as $file) {
        foreach ((array) (Yaml::parseFile($file)['routes'] ?? []) as $route) {
            if (trim((string) ($route['path'] ?? ''), '/') === trim($path, '/')) {
                return (string) ($route['token']['header'] ?? 'Authorization');
            }
        }
    }
    return 'X-Signature';
}

/**
 * Checkpoints that POST change state, so they run once and in order; each GET is re-read until
 * it is stable and meets its expectation, or the converge timeout passes.
 *
 * @return array{0: list<array<string, mixed>>, 1: list<string>}
 */
function runSequential(int $port, array $scenario, array $captures, ?int $mockPort, string $ws): array
{
    $out = [];
    $misses = [];
    foreach ($scenario['checkpoints'] as $cp) {
        if (isset($cp['post'])) {
            $body = resolvePlaceholders($cp['body'] ?? null, $captures);
            $headers = [];
            if ($cp['signed'] ?? false) {
                $headers[signatureHeader($ws, $scenario, $cp['post'])] = hash_hmac('sha256', (string) json_encode($body), WEBHOOK_SECRET);
            }
            [$status, $resp] = http($port, 'POST', $cp['post'], $body, $headers);
            $out[] = ['checkpoint' => $cp['name'], 'endpoint' => 'POST ' . $cp['post'], 'status' => $status, 'body' => $resp];
        } else {
            $deadline = time() + CONVERGE_TIMEOUT;
            $last = null;
            while (true) {
                $record = readCheckpoints($port, [$cp], $captures, $mockPort)[0];
                $snap = canonical($record);
                if (($snap === $last && satisfied($cp, $record['status'], $record['body'])) || time() > $deadline) {
                    break;
                }
                $last = $snap;
                sleep(1);
            }
            $out[] = $record;
        }
        $final = $out[array_key_last($out)];
        if (!satisfied($cp, $final['status'], $final['body'])) {
            $misses[] = $cp['name'];
        }
    }
    return [$out, $misses];
}

/**
 * `<context>/<query>` of each query that declares no `sort`: its items are a set (0008 §7).
 *
 * @return list<string>
 */
function unsortedQueries(string $modelDir): array
{
    $out = [];
    foreach (glob("$modelDir/*.y*ml") ?: [] as $file) {
        foreach (explode("\n---", (string) file_get_contents($file)) as $chunk) {
            $doc = Yaml::parse($chunk);
            if (is_array($doc) && ($doc['kind'] ?? null) === 'query' && !isset($doc['parameters']['properties']['sort'])) {
                $out[] = ($doc['scope']['boundedContext'] ?? '') . '/' . $doc['name'];
            }
        }
    }
    return $out;
}

/** The outbound mock (0010 §5): every first call to a path answers 500, later ones 200. */
const MOCK_ROUTER = <<<'PHP'
<?php
$routes = json_decode((string) getenv('MOCK_ROUTES'), true) ?: [];
$state = '/tmp/c4mock.json';
$calls = is_file($state) ? json_decode((string) file_get_contents($state), true) : [];
[$system, $rest] = array_pad(explode('/', trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'), 2), 2, '');
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($rest !== 'calls') { http_response_code(404); echo '{}'; return; }
    $seen = array_values(array_filter($calls, fn ($c) => $c['system'] === $system));
    usort($seen, fn ($a, $b) => $b['order'] <=> $a['order']);
    echo json_encode(['capability' => $seen[0]['capability'] ?? null, 'attempts' => $seen[0]['attempts'] ?? 0]);
    return;
}
$capability = $rest;
foreach ($routes[$system] ?? [] as $r) {
    if ($r['method'] === $_SERVER['REQUEST_METHOD'] && trim($r['path'], '/') === $rest) { $capability = $r['capability']; }
}
$key = "$system|$capability";
$calls[$key] ??= ['system' => $system, 'capability' => $capability, 'attempts' => 0, 'order' => 0];
$calls[$key]['attempts']++;
$calls[$key]['order'] = array_sum(array_column($calls, 'attempts'));
file_put_contents($state, json_encode($calls));
http_response_code($calls[$key]['attempts'] === 1 ? 500 : 200);
echo json_encode(['ok' => $calls[$key]['attempts'] > 1]);
PHP;

/** @return array<string, list<array{method: string, path: string, capability: string}>> */
function outboundRoutes(string $ws, array $scenario): array
{
    $out = [];
    foreach (glob("$ws/" . ($scenario['wiring'] ?? '-') . '/outbound/*.yaml') ?: [] as $file) {
        $doc = (array) Yaml::parseFile($file);
        foreach ((array) ($doc['calls'] ?? []) as $name => $call) {
            $out[(string) ($doc['system'] ?? basename($file, '.yaml'))][] = [
                'method' => strtoupper((string) ($call['method'] ?? 'POST')),
                'path' => (string) ($call['path'] ?? '/'),
                'capability' => (string) $name,
            ];
        }
    }
    return $out;
}

/** @return array<string, string> the app env that points every outbound system at the mock */
function mockEnv(string $ws, array $scenario): array
{
    $env = [];
    foreach (glob("$ws/" . ($scenario['wiring'] ?? '-') . '/outbound/*.yaml') ?: [] as $file) {
        $doc = (array) Yaml::parseFile($file);
        $system = (string) ($doc['system'] ?? basename($file, '.yaml'));
        $url = 'http://mock:' . MOCK_INTERNAL . '/' . $system;
        $env[strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '_', $system)) . '_BASE_URL'] = $url;
        if (preg_match('/^\$\{([A-Z0-9_]+)\}$/', (string) ($doc['base-url'] ?? ''), $m) === 1) {
            $env[$m[1]] = $url;
        }
    }
    foreach (glob("$ws/" . ($scenario['wiring'] ?? '-') . '/inbound/*.yaml') ?: [] as $file) {
        foreach ((array) (Yaml::parseFile($file)['routes'] ?? []) as $route) {
            if (isset($route['token']['env'])) {
                $env[(string) $route['token']['env']] = WEBHOOK_SECRET;
            }
        }
    }
    return $env;
}

function normalizeAll(array $steps, array $checkpoints, array $captures): array
{
    $idmap = [];
    foreach ($captures as $k => $v) {
        $idmap[$v] = "\u{AB}$k\u{BB}";
    }
    $nsteps = [];
    foreach ($steps as $o) {
        $body = normalizeValue($o['body'], $idmap);
        if (is_array($body) && array_is_list($body)) {
            $body = sortRows($body);
        }
        $path = explode('?', explode(' ', $o['endpoint'], 2)[1] ?? '')[0];
        if (is_array($body) && is_array($body['items'] ?? null) && in_array($path, UNSORTED, true)) {
            $body['items'] = sortRows($body['items']);
        }
        $nsteps[] = ['step' => $o['step'], 'endpoint' => $o['endpoint'], 'status' => $o['status'], 'body' => $body];
    }
    $ncps = [];
    foreach ($checkpoints as $o) {
        $body = $o['body'];
        // every read of the event tap is an event window, whatever the checkpoint's name (the golden does so)
        if ($o['checkpoint'] === 'events' || $o['endpoint'] === 'GET _dev/events') {
            $rows = [];
            foreach (is_array($body) ? $body : [] as $r) {
                $rows[] = [
                    'aggregate' => strtolower((string) ($r['aggregate'] ?? '')),
                    'aggregateId' => $idmap[$r['aggregate_id'] ?? null] ?? ($r['aggregate_id'] ?? null),
                    'event' => canonEvent((string) ($r['event'] ?? '')),
                    'playhead' => $r['playhead'] ?? null,
                    'payload' => normalizeValue($r['payload'] ?? null, $idmap),
                ];
            }
            $body = $rows;
        } else {
            $body = normalizeValue($body, $idmap);
            if (is_array($body) && array_is_list($body)) {
                $body = sortRows($body);
            }
            $path = explode('?', explode(' ', $o['endpoint'], 2)[1] ?? '')[0];
            if (is_array($body) && is_array($body['items'] ?? null) && in_array($path, UNSORTED, true)) {
                $body['items'] = sortRows($body['items']);
            }
        }
        $ncps[] = ['checkpoint' => $o['checkpoint'], 'endpoint' => $o['endpoint'], 'status' => $o['status'], 'body' => $body];
    }
    return ['steps' => $nsteps, 'checkpoints' => $ncps];
}

function flattenValue(string $prefix, mixed $value, array &$out): void
{
    if (is_array($value) && !array_is_list($value)) {
        if ($value === []) {
            $out[$prefix] = (object) [];
            return;
        }
        foreach ($value as $k => $v) {
            flattenValue($prefix === '' ? (string) $k : "$prefix.$k", $v, $out);
        }
        return;
    }
    if (is_array($value)) {
        if ($value === []) {
            $out[$prefix] = [];
            return;
        }
        foreach ($value as $i => $v) {
            flattenValue($prefix . "[$i]", $v, $out);
        }
        return;
    }
    $out[$prefix] = $value;
}

function compare(array $mine, array $golden, array $registry, string $target): array
{
    $failures = [];
    $accepted = [];
    foreach (['steps' => 'step', 'checkpoints' => 'checkpoint'] as $kind => $nameKey) {
        foreach ($golden[$kind] as $i => $g) {
            $m = $mine[$kind][$i] ?? ['status' => null, 'body' => null];
            $endpoint = $g['endpoint'] . '#' . $g[$nameKey];
            $fg = [];
            $fm = [];
            flattenValue('', ['status' => $g['status'], 'body' => $g['body']], $fg);
            flattenValue('', ['status' => $m['status'], 'body' => $m['body']], $fm);
            foreach (array_unique(array_merge(array_keys($fg), array_keys($fm))) as $field) {
                $a = array_key_exists($field, $fg) ? canonical($fg[$field]) : '<absent>';
                $b = array_key_exists($field, $fm) ? canonical($fm[$field]) : '<absent>';
                if ($a === $b) {
                    continue;
                }
                $entry = ['endpoint' => $endpoint, 'field' => $field, 'golden' => $a, 'got' => $b];
                $registered = false;
                foreach ($registry as $reg) {
                    if (isset($reg['targets']) && !in_array($target, $reg['targets'], true)) {
                        continue;
                    }
                    if (fnmatch($reg['endpoint'], $endpoint) && fnmatch($reg['field'], $field)) {
                        $registered = true;
                        break;
                    }
                }
                if ($registered) {
                    $accepted[] = $entry;
                } else {
                    $failures[] = $entry;
                }
            }
        }
    }
    return [$failures, $accepted];
}

// ---------------------------------------------------------------- main

$args = array_slice($argv, 1);
$flags = array_filter($args, fn ($a) => str_starts_with($a, '--'));
$app = array_values(array_filter($args, fn ($a) => !str_starts_with($a, '--')))[0] ?? null;
if ($app === null) {
    fwrite(STDERR, "usage: php scripts/conformance.php <app> [--keep] [--skip-gen] [--record]\n");
    exit(2);
}
$keep = in_array('--keep', $flags, true);
$skipGen = in_array('--skip-gen', $flags, true);
$record = in_array('--record', $flags, true);

$scenario = Yaml::parseFile("$ext/scenarios/$app.yaml");
$registry = Yaml::parseFile("$ext/registry.yaml")['divergences'] ?? [];
$goldenPath = "$ext/golden/$app.observations.json";
define('UNSORTED', unsortedQueries("$ws/{$scenario['model']}"));
$sequential = array_filter($scenario['checkpoints'], fn ($cp) => isset($cp['post'])) !== [];
$routes = outboundRoutes($ws, $scenario);
$wiring = isset($scenario['wiring']) ? ' --wiring ' . escapeshellarg("$ws/{$scenario['wiring']}") : '';

$exit = 0;
$only = null;
foreach ($flags as $flag) {
    if (str_starts_with($flag, '--only=')) {
        $only = substr($flag, 7);
    }
}
foreach (TARGETS as $tname => $tcfg) {
    if ($only !== null && $tname !== $only) {
        continue;
    }
    if (!in_array($tname, $scenario['targets'], true)) {
        say("$tname: not in scenario targets — skipped");
        continue;
    }
    $appdir = "$work/$app/$tname";
    $stack = "$appdir/generated/{$tcfg['slug']}";
    // a session of its own keeps to its own stack names too
    $project = (getenv('C4_STACK_PREFIX') ?: 'c4-esdm-2-symfony-') . "$app-$tname";
    // env overrides let parallel sessions keep to their own port range
    $port = (int) (getenv('C4_API_PORT') ?: $tcfg['port']);
    $tcfg['mock'] = (int) (getenv('C4_MOCK_PORT') ?: $tcfg['mock']);

    if (!$skipGen) {
        sh('rm -rf ' . escapeshellarg($appdir) . ' && mkdir -p ' . escapeshellarg($appdir));
        say("$tname: generating");
        sh('ESDM_BIN=' . escapeshellarg("$repo/tools/esdm") . ' php ' . escapeshellarg("$repo/bin/esdmgen")
            . ' generate ' . escapeshellarg($appdir)
            . ' --target ' . escapeshellarg($tcfg['target'])
            . ' --model ' . escapeshellarg("$ws/{$scenario['model']}")
            . ' --out ' . escapeshellarg("$appdir/generated") . $wiring);
        $compose = Yaml::parseFile("$stack/compose.yaml");
        $env = mockEnv($ws, $scenario);
        foreach ($compose['services'] as $name => &$svc) {
            if ($name === 'api') {
                $svc['ports'] = ["127.0.0.1:$port:" . API_INTERNAL];
            } else {
                unset($svc['ports']);
            }
            if ($env !== [] && isset($svc['build']) && is_array($svc['environment'] ?? null)) {
                $svc['environment'] = array_merge($svc['environment'], $env);
            }
        }
        unset($svc);
        if ($routes !== []) {
            file_put_contents("$stack/c4mock.php", MOCK_ROUTER);
            $compose['services']['mock'] = [
                'image' => 'php:8.3-cli',
                'command' => ['php', '-S', '0.0.0.0:' . MOCK_INTERNAL, '/c4/c4mock.php'],
                'environment' => ['MOCK_ROUTES' => json_encode($routes)],
                'volumes' => ["$stack/c4mock.php:/c4/c4mock.php:ro"],
                'ports' => ["127.0.0.1:{$tcfg['mock']}:" . MOCK_INTERNAL],
            ];
        }
        file_put_contents("$stack/compose.yaml", Yaml::dump($compose, 6, 2));
    }

    try {
        say("$tname: booting on :$port");
        // a stack left by --keep would hand its data to this run
        sh("docker compose -p $project -f " . escapeshellarg("$stack/compose.yaml") . ' down -v --remove-orphans');
        sh("docker compose -p $project -f " . escapeshellarg("$stack/compose.yaml") . ' up -d --build --quiet-pull');
        $deadline = time() + READY_TIMEOUT;
        while (time() < $deadline) {
            try {
                if (http($port, 'GET', '_dev/catalog')[0] === 200) {
                    break;
                }
            } catch (Throwable) {
            }
            sleep(2);
        }
        if (time() >= $deadline) {
            throw new RuntimeException("$tname: api not ready in " . READY_TIMEOUT . 's');
        }
        say("$tname: running scenario");
        $mockPort = $routes !== [] ? $tcfg['mock'] : null;
        [$steps, $captures] = runSteps($port, $scenario['steps']);
        $misses = [];
        if ($sequential) {
            [$cps, $misses] = runSequential($port, $scenario, $captures, $mockPort, $ws);
        } else {
            $cps = converge($port, $scenario['checkpoints'], $captures, $mockPort);
        }
        $mine = normalizeAll($steps, $cps, $captures);
        file_put_contents("$appdir/observations.json", json_encode($mine, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach ($misses as $name) {
            say("$tname: FAIL checkpoint $name does not meet the scenario's expectation");
        }

        if ($record && $tname === 'symfony') {
            file_put_contents($goldenPath, json_encode($mine, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            say("$tname: golden RECORDED -> $goldenPath");
            continue;
        }

        if (!is_file($goldenPath)) {
            say("$tname: recorded, not compared: no golden (observations in $appdir/observations.json)");
            $exit |= $misses === [] ? 0 : 1;
            continue;
        }
        $golden = json_decode((string) file_get_contents($goldenPath), true);
        [$failures, $accepted] = compare($mine, $golden, $registry, $tname);
        foreach ($accepted as $d) {
            say("$tname: registered divergence {$d['endpoint']} {$d['field']}");
        }
        foreach ($failures as $d) {
            say("$tname: FAIL {$d['endpoint']} {$d['field']}: golden={$d['golden']} got={$d['got']}");
        }
        $failed = $failures !== [] || $misses !== [];
        say("$tname: " . (!$failed ? 'PASS' : 'FAIL (' . count($failures) . ' unregistered divergences, ' . count($misses) . ' unmet expectations)'));
        $exit |= $failed ? 1 : 0;
    } finally {
        if (!$keep) {
            sh("docker compose -p $project -f " . escapeshellarg("$stack/compose.yaml") . ' down -v --remove-orphans --rmi local');
        }
    }
}

exit($exit);
