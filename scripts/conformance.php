<?php

declare(strict_types=1);

/**
 * C4 conformance runner for the symfony targets: the runner contract of ../esdm-extensions/conformance/README.md.
 * `--record` rewrites the golden observation files (review those diffs like spec changes).
 *
 * Usage: php scripts/conformance.php <app> [--keep] [--skip-gen] [--record] [--only=<target>]
 */

use Esdm\Generator\Conformance\ConformanceParts;
use Esdm\Generator\Conformance\ConformanceRules;
use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/ConformanceRules.php';
require_once __DIR__ . '/ConformanceParts.php';

const TARGETS = [
    'symfony-postgres' => ['target' => 'symfony-postgres', 'slug' => 'symfony-postgres', 'port' => 18120, 'mock' => 18124],
    'symfony-esdb' => ['target' => 'symfony-eventsourcingdb', 'slug' => 'symfony-esdb', 'port' => 18121, 'mock' => 18125],
];
const READY_TIMEOUT = 600;
const CONVERGE_TIMEOUT = 90;

$repo = dirname(__DIR__);
$ws = dirname($repo);
$ext = getenv('C4_DIR') ?: $ws . '/esdm-extensions/conformance';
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
    foreach ($http_response_header as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    $parsed = json_decode($raw);
    return [$status, json_last_error() === JSON_ERROR_NONE ? $parsed : $raw];
}

function resolvePlaceholders(mixed $value, array $captures): mixed
{
    if (is_string($value)) {
        foreach ($captures as $k => $v) {
            $value = str_replace('$' . $k, $v, $value);
        }
        return $value;
    }
    return is_array($value) ? array_map(fn ($v) => resolvePlaceholders($v, $captures), $value) : $value;
}

function runSteps(int $port, array $steps): array
{
    $captures = [];
    $out = [];
    foreach ($steps as $step) {
        if (isset($step['get'])) {
            $deadline = time() + ($step['poll_timeout'] ?? 45);
            while (true) {
                [$status, $resp] = http($port, 'GET', (string) resolvePlaceholders($step['get'], $captures));
                $ok = ConformanceRules::hasRows($step, $resp);
                if ($ok || !($step['poll'] ?? false) || time() > $deadline) {
                    break;
                }
                usleep(1_000_000);
            }
        } else {
            [$status, $resp] = http($port, 'POST', $step['post'], resolvePlaceholders($step['body'] ?? null, $captures));
        }
        $captures = ConformanceRules::capture($captures, $step, $resp);
        $out[] = ['name' => $step['name'], 'endpoint' => isset($step['get']) ? 'GET ' . $step['get'] : 'POST ' . $step['post'], 'status' => $status, 'body' => $resp];
    }
    return [$out, $captures];
}

function readCheckpoints(int $port, array $checkpoints, array $captures, ?int $mockPort): array
{
    $out = [];
    foreach ($checkpoints as $cp) {
        $path = (string) resolvePlaceholders($cp['get'], $captures);
        [$status, $resp] = http(str_starts_with($path, 'mock/') && $mockPort !== null ? $mockPort : $port, 'GET', $path);
        $out[] = ['name' => $cp['name'], 'endpoint' => 'GET ' . $cp['get'], 'status' => $status, 'body' => $resp];
    }
    return $out;
}

/** The scenario's own expectation of a checkpoint (expect / contains / count), if it has one. */
function satisfied(array $cp, int $status, mixed $body): bool
{
    if (array_key_exists('expect', $cp)) {
        if (is_int($cp['expect'])) {
            return $status === $cp['expect'];
        }
        foreach ((array) $cp['expect'] as $k => $v) {
            if (!is_object($body) || ($body->{$k} ?? null) !== $v) {
                return false;
            }
        }
        return true;
    }
    if (array_key_exists('contains', $cp)) {
        return str_contains((string) json_encode($body), (string) $cp['contains']);
    }
    return !array_key_exists('count', $cp) || (is_array($body) && count($body) === $cp['count']);
}

/**
 * Checkpoints that POST change state, so they run once and in order; each GET is read again until it is stable and
 * meets its expectation, or the time to converge passes.
 *
 * @return array{0: list<array<string, mixed>>, 1: list<string>}
 */
function runSequential(int $port, array $checkpoints, array $captures, ?int $mockPort, array $wiring): array
{
    $out = [];
    $misses = [];
    foreach ($checkpoints as $cp) {
        if (isset($cp['post'])) {
            $body = resolvePlaceholders($cp['body'] ?? null, $captures);
            $headers = ($cp['signed'] ?? false)
                ? [ConformanceParts::signatureHeader($wiring, $cp['post']) => hash_hmac('sha256', (string) json_encode($body), ConformanceParts::WEBHOOK_SECRET)]
                : [];
            [$status, $resp] = http($port, 'POST', $cp['post'], $body, $headers);
            $record = ['name' => $cp['name'], 'endpoint' => 'POST ' . $cp['post'], 'status' => $status, 'body' => $resp];
        } else {
            $deadline = time() + CONVERGE_TIMEOUT;
            $last = null;
            while (true) {
                $record = readCheckpoints($port, [$cp], $captures, $mockPort)[0];
                $snap = ConformanceRules::canonical((object) $record);
                if (($snap === $last && satisfied($cp, $record['status'], $record['body'])) || time() > $deadline) {
                    break;
                }
                $last = $snap;
                sleep(1);
            }
        }
        $out[] = $record;
        if (!satisfied($cp, $record['status'], $record['body'])) {
            $misses[] = $cp['name'];
        }
    }
    return [$out, $misses];
}

/**
 * `<context>/<query>` of each query that declares no `sort`: its items are a set (0008 section 7).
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

/** The records as the golden file holds them. @param list<string> $unsorted */
function normalized(string $kind, array $records, array $captures, array $unsorted): array
{
    return array_map(static function (array $o) use ($kind, $captures, $unsorted): array {
        $path = explode('?', explode(' ', $o['endpoint'], 2)[1] ?? '')[0];

        return [$kind => $o['name'], 'endpoint' => $o['endpoint'], 'status' => $o['status'], 'body' => ConformanceRules::normalize($o['endpoint'], !in_array($path, $unsorted, true), $captures, $o['body'])];
    }, $records);
}

/** @return list<stdClass> the records of an observation file, as `ConformanceRules::compare` takes them */
function observations(stdClass $file): array
{
    $out = [];
    foreach (['steps' => 'step', 'checkpoints' => 'checkpoint'] as $of => $kind) {
        foreach ($file->{$of} as $r) {
            $out[] = (object) ['kind' => $kind, 'key' => $r->endpoint . '#' . $r->{$kind}, 'status' => $r->status, 'body' => $r->body];
        }
    }
    return $out;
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

$scenario = ConformanceParts::mapsKept(Yaml::parseFile("$ext/scenarios/$app.yaml", Yaml::PARSE_OBJECT_FOR_MAP));
$registry = Yaml::parseFile("$ext/registry.yaml")['divergences'] ?? [];
$goldenPath = "$ext/golden/$app.observations.json";
if (!$record && !is_file($goldenPath)) {
    say("FAIL no golden file $goldenPath: nothing to compare with (--record writes it)");
    exit(1);
}
$unsorted = unsortedQueries("$ws/{$scenario['model']}");
$sequential = array_filter($scenario['checkpoints'], fn ($cp) => isset($cp['post'])) !== [];
// the generator takes the external systems beside a model by itself, so such an app gets the mock too
$beside = dirname($scenario['model']) . '/external-systems';
$wiringDir = $scenario['wiring'] ?? (is_dir("$ws/$beside") ? $beside : null);
$wired = $wiringDir !== null ? ConformanceParts::wiring("$ws/$wiringDir") : null;
$wiring = $wiringDir !== null ? ' --wiring ' . escapeshellarg("$ws/$wiringDir") : '';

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
        if ($wired !== null) {
            file_put_contents("$stack/c4mock.php", ConformanceParts::MOCK_SOURCE);
        }
        $compose = ConformanceParts::runCompose(ConformanceParts::merged($stack, $project), ['api' => $port, 'mock' => $tcfg['mock']], $wired, "$stack/c4mock.php");
        file_put_contents("$stack/compose.yaml", json_encode($compose, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    try {
        say("$tname: booting on :$port");
        // a stack left by --keep would hand its data to this run
        sh("docker compose -p $project -f " . escapeshellarg("$stack/compose.yaml") . ' down -v --remove-orphans');
        sh("docker compose -p $project -f " . escapeshellarg("$stack/compose.yaml") . ' up -d --build --quiet-pull');
        $deadline = time() + READY_TIMEOUT;
        while (time() < $deadline) {
            try {
                if (http($port, 'GET', 'health/ready')[0] === 200) {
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
        $mockPort = $wired !== null ? $tcfg['mock'] : null;
        [$steps, $captures] = runSteps($port, $scenario['steps']);
        $misses = [];
        if ($sequential) {
            [$cps, $misses] = runSequential($port, $scenario['checkpoints'], $captures, $mockPort, $wired ?? ['outbound' => [], 'inbound' => []]);
        } else {
            ['records' => $cps, 'settled' => $settled] = ConformanceParts::converge(fn () => readCheckpoints($port, $scenario['checkpoints'], $captures, $mockPort), timeoutMs: CONVERGE_TIMEOUT * 1000);
            if (!$settled) {
                say('WARN: checkpoints did not stabilize in ' . CONVERGE_TIMEOUT . 's');
            }
        }
        $mine = json_encode([
            'steps' => normalized('step', $steps, $captures, $unsorted),
            'checkpoints' => normalized('checkpoint', $cps, $captures, $unsorted),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents("$appdir/observations.json", $mine);
        foreach ($misses as $name) {
            say("$tname: FAIL checkpoint $name does not meet the scenario's expectation");
        }

        if ($record && $tname === 'symfony-postgres') {
            file_put_contents($goldenPath, $mine . "\n");
            say("$tname: golden RECORDED -> $goldenPath");
            continue;
        }

        ['passed' => $passed, 'divergences' => $divergences] = ConformanceRules::compare(observations(json_decode((string) file_get_contents($goldenPath))), observations(json_decode($mine)), $registry, $tname);
        foreach ($divergences as $d) {
            say($d['masked']
                ? "$tname: registered divergence {$d['record']} {$d['field']}"
                : "$tname: FAIL {$d['record']} {$d['field']}: golden={$d['golden']} got={$d['got']}");
        }
        $failed = !$passed || $misses !== [];
        $open = count(array_filter($divergences, static fn (array $d): bool => !$d['masked']));
        say("$tname: " . (!$failed ? 'PASS' : "FAIL ($open unregistered divergences, " . count($misses) . ' unmet expectations)'));
        $exit |= $failed ? 1 : 0;
    } finally {
        if (!$keep) {
            sh("docker compose -p $project -f " . escapeshellarg("$stack/compose.yaml") . ' down -v --remove-orphans --rmi local');
        }
    }
}

exit($exit);
