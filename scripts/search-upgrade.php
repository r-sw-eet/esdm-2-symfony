<?php

declare(strict_types=1);

/**
 * Search-upgrade test (both targets): boots the generated library app, fills the catalog, turns its
 * read model back into the schema an older generator made (no derived fields, no vocabulary, no mark, no
 * word indexes), boots the worker again with writes going on, and checks that the search finds every row
 * and the vocabulary has exactly the words of the rows. A second boot must change nothing.
 *
 * Usage: php scripts/search-upgrade.php [--only=symfony-postgres|symfony-esdb] [--keep]   (exit 0 = PASS)
 */

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/ConformanceParts.php';

use Esdm\Generator\Conformance\ConformanceParts;

const TARGETS = [
    'symfony-postgres' => ['target' => 'symfony-postgres', 'slug' => 'symfony-postgres', 'port' => 18127, 'worker' => 'worker'],
    'symfony-esdb' => ['target' => 'symfony-eventsourcingdb', 'slug' => 'symfony-esdb', 'port' => 18128, 'worker' => 'worker'],
];
const PROBE = 'upgradeprobe';
const BEFORE = 30;
const DURING = 20;

$repo = dirname(__DIR__);
$library = dirname($repo) . '/esdm-extensions/examples/library';
$keep = in_array('--keep', $argv, true);
$only = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = substr($arg, 7);
    }
}

function say(string $msg): void
{
    fwrite(STDOUT, '[search-upgrade] ' . $msg . "\n");
}

function sh(string $cmd, ?string $stdin = null): string
{
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException("cannot run: $cmd");
    }
    fwrite($pipes[0], $stdin ?? '');
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException("command failed: $cmd\n" . $out . $err);
    }

    return $out;
}

function postTo(int $port, string $path, array $body): int
{
    $json = (string) json_encode($body);
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 30);
    if ($socket === false) {
        return 0;
    }
    stream_set_timeout($socket, 60);
    fwrite($socket, "POST $path HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\nContent-Length: "
        . strlen($json) . "\r\nConnection: close\r\n\r\n" . $json);
    $response = (string) stream_get_contents($socket);
    fclose($socket);

    return preg_match('#^HTTP/1\.[01] (\d{3})#', $response, $m) ? (int) $m[1] : 0;
}

/** @return array<string, mixed>|null */
function search(int $port, string $q): ?array
{
    $body = @file_get_contents('http://127.0.0.1:' . $port . '/circulation/search-catalog?q=' . rawurlencode($q));

    return $body === false ? null : json_decode($body, true);
}

function addCopies(int $port, int $from, int $count): void
{
    for ($i = $from; $i < $from + $count; $i++) {
        $body = [
            'titleId' => sprintf('00000000-0000-4000-8000-%012d', $i), 'title' => 'Upgradeprobe Band ' . $i . ' Wörterbuch',
            'authors' => 'Autorin Nummer' . $i, 'subjects' => ['Probe', 'Thema' . ($i % 4)], 'genre' => $i % 2 === 0 ? 'Roman' : 'Krimi',
            'branch' => 'Hiltrup', 'lat' => 51.9, 'lng' => 7.6, 'inventoryNumber' => 'UP-' . $i, 'shelfMark' => 'U ' . $i,
        ];
        // a thread of the api that served nothing yet answers 503 STARTING until the rows are upgraded
        for ($tries = 0; ($status = postTo($port, '/circulation/add-copy', $body)) === 503 && $tries < 60; $tries++) {
            sleep(1);
        }
        if ($status !== 200) {
            throw new RuntimeException("add-copy $i answered $status");
        }
    }
}

function waitFor(string $what, int $seconds, \Closure $done): void
{
    $deadline = time() + $seconds;
    while (time() < $deadline) {
        if ($done()) {
            return;
        }
        sleep(2);
    }
    throw new RuntimeException("timed out waiting for $what");
}

function check(bool $ok, string $what, array &$failures): void
{
    say(($ok ? 'ok   ' : 'FAIL ') . $what);
    if (!$ok) {
        $failures[] = $what;
    }
}

function mongo(string $compose, string $js): string
{
    return trim(sh("$compose exec -T readstore mongosh --quiet app --eval " . escapeshellarg($js)));
}

/**
 * The derived fields of each copy, the vocabulary beside the words the rows hold, the word indexes and the mark.
 *
 * @return array{rows: string, bare: string, vocabulary: string, held: string, indexes: string, mark: string}
 */
function mongoState(string $compose): array
{
    $words = "r => ['_words', '_second'].flatMap(p => Object.values(r[p] || {}).flat(Infinity))";
    $state = mongo($compose, "const held = $words; const rows = db.rm_catalog.find().sort({inventoryNumber: 1, titleId: 1}).toArray();"
        . "print(JSON.stringify({rows: rows.map(r => r.titleId + ' ' + JSON.stringify([r._sort, r._words, r._second])).sort().join('\\n'),"
        . "bare: String(db.rm_catalog.countDocuments({_words: {\$exists: false}})),"
        . "vocabulary: db.rm_catalog_vocabulary.find({_id: {\$type: 'string'}}).toArray().map(w => w._id).sort().join(','),"
        . "held: [...new Set(rows.flatMap(held).filter(w => typeof w === 'string' && w !== ''))].sort().join(','),"
        . "indexes: db.rm_catalog.getIndexes().map(i => Object.keys(i.key)[0]).filter(k => k.startsWith('_words') || k.startsWith('_second')).sort().join(','),"
        . "mark: String((db.derived_fields.findOne({_id: 'rm_catalog'}) || {}).definition)}))");

    return json_decode($state, true, flags: JSON_THROW_ON_ERROR);
}

function mongoOldSchema(string $compose): void
{
    mongo($compose, "db.rm_catalog.updateMany({}, {\$unset: {_words: '', _second: '', _sort: ''}}); db.rm_catalog_vocabulary.drop(); db.derived_fields.deleteOne({_id: 'rm_catalog'});"
        . "db.rm_catalog.getIndexes().filter(i => Object.keys(i.key).some(k => k.startsWith('_') && k !== '_id')).forEach(i => db.rm_catalog.dropIndex(i.name));");
}

$failures = [];
foreach (TARGETS as $name => $cfg) {
    if ($only !== null && $only !== $name) {
        continue;
    }
    $work = "$repo/.c4work/search-upgrade/$name";
    $stack = "$work/generated/{$cfg['slug']}";
    $compose = 'docker compose -p esdm-2-symfony-search-upgrade-' . $name . ' -f ' . escapeshellarg("$stack/compose.yaml");
    $port = $cfg['port'];

    sh('rm -rf ' . escapeshellarg($work) . ' && mkdir -p ' . escapeshellarg($work));
    say("$name: generating");
    sh('ESDM_BIN=' . escapeshellarg("$repo/tools/esdm") . ' php ' . escapeshellarg("$repo/bin/esdmgen") . ' generate ' . escapeshellarg($work)
        . ' --target ' . $cfg['target'] . ' --model ' . escapeshellarg("$library/model") . ' --wiring ' . escapeshellarg("$library/external-systems")
        . ' --out ' . escapeshellarg("$work/generated"));
    $spec = ConformanceParts::merged($stack, 'esdm-2-symfony-search-upgrade-' . $name);
    foreach ($spec['services'] as $service => &$svc) {
        if ($service === 'api') {
            $svc['ports'] = ["127.0.0.1:$port:8000"];
        } else {
            unset($svc['ports']);
        }
        // a closed port: the run never calls a real provider
        if (isset($svc['build'])) {
            $svc['environment']['MAILER_BASE_URL'] = 'http://127.0.0.1:1';
        }
    }
    unset($svc);
    file_put_contents("$stack/compose.yaml", json_encode($spec, JSON_THROW_ON_ERROR));

    try {
        say("$name: booting on :$port");
        sh("$compose down -v --remove-orphans");
        sh("$compose up -d --build --quiet-pull");
        waitFor('the api', 600, static fn (): bool => @file_get_contents("http://127.0.0.1:$port/health/ready") !== false);

        addCopies($port, 0, BEFORE);
        waitFor('the first copies', 120, static fn (): bool => (search($port, PROBE)['total'] ?? 0) === BEFORE);
        $fresh = mongoState($compose);

        say("$name: back to the old schema, worker stopped");
        sh("$compose stop {$cfg['worker']}");
        mongoOldSchema($compose);

        say("$name: first boot, with writes going on");
        $since = gmdate('Y-m-d\TH:i:s\Z');
        sh("$compose start {$cfg['worker']}");
        addCopies($port, BEFORE, DURING);
        waitFor('the search over old and new rows', 180, static fn (): bool => (search($port, PROBE)['total'] ?? 0) === BEFORE + DURING);
        $after = mongoState($compose);
        $log = sh("$compose logs --no-color --since $since {$cfg['worker']}");

        check(str_contains($log, 'rm_catalog: upgrade done'), "$name: the boot upgraded the rows", $failures);
        check($after['bare'] === '0', "$name: no row is left without words", $failures);
        $lines = static fn (string $text): array => explode("\n", $text);
        $lost = array_diff($lines($fresh['rows']), $lines($after['rows']));
        check($lost === [], "$name: every old row has the derived fields a fresh build gave it" . ($lost === [] ? '' : ': ' . implode(' / ', array_slice($lost, 0, 2))), $failures);
        check($after['vocabulary'] !== '' && $after['vocabulary'] === $after['held'], "$name: the vocabulary has exactly the words of the rows", $failures);
        check($after['indexes'] !== '' && $after['indexes'] === $fresh['indexes'], "$name: the word indexes are back", $failures);
        check($after['mark'] === $fresh['mark'], "$name: the mark is back", $failures);
        $hit = search($port, 'Wörterbuch Nummer3');
        check(($hit['total'] ?? 0) > 0, "$name: a search over old rows finds them by word", $failures);

        say("$name: second boot");
        $since = gmdate('Y-m-d\TH:i:s\Z');
        $before = $after;
        sh("$compose restart {$cfg['worker']}");
        sleep(20);
        check(!str_contains(sh("$compose logs --no-color --since $since {$cfg['worker']}"), 'rm_catalog: upgrade'), "$name: the second boot upgrades nothing", $failures);
        $again = mongoState($compose);
        check($again === $before, "$name: the second boot changes nothing", $failures);
    } finally {
        if (!$keep) {
            sh("$compose down -v --remove-orphans --rmi local");
        }
    }
}

say($failures === [] ? 'PASS' : 'FAIL (' . count($failures) . ')');
exit($failures === [] ? 0 : 1);
