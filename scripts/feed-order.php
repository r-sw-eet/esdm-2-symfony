<?php

declare(strict_types=1);

/**
 * Feed-order test (symfony-postgres): boots the generated todo app, appends concurrently over
 * HTTP while a reader follows `id > cursor`, and fails on any stored event the reader never saw.
 *
 * Usage: php scripts/feed-order.php [--keep] [--skip-gen]   (exit 0 = no event lost)
 */

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/ConformanceParts.php';

use Esdm\Generator\Conformance\ConformanceParts;

const PORT = 18126;
const PROJECT = 'esdm-2-symfony-feed-order';
const HOLD_SECONDS = 3;

$repo = dirname(__DIR__);
$app = "$repo/.c4work/feed-order";
$stack = "$app/generated/symfony-postgres";
$compose = 'docker compose -p ' . PROJECT . ' -f ' . escapeshellarg("$stack/compose.yaml");
$keep = in_array('--keep', $argv, true);

function say(string $msg): void
{
    fwrite(STDOUT, '[feed-order] ' . $msg . "\n");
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

/** @return array{0: int, 1: string} status and body */
function post(string $path, array $body): array
{
    $json = (string) json_encode($body);
    $socket = @stream_socket_client('tcp://127.0.0.1:' . PORT, $errno, $error, 30);
    if ($socket === false) {
        return [0, $error];
    }
    stream_set_timeout($socket, 60);
    fwrite($socket, "POST $path HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\nContent-Length: "
        . strlen($json) . "\r\nConnection: close\r\n\r\n" . $json);
    $response = (string) stream_get_contents($socket);
    fclose($socket);
    $status = preg_match('#^HTTP/1\.[01] (\d{3})#', $response, $m) ? (int) $m[1] : 0;

    return [$status, (string) substr($response, (int) strpos($response, "\r\n\r\n") + 4)];
}

function get(string $path): string
{
    return (string) @file_get_contents('http://127.0.0.1:' . PORT . $path);
}

/** Forks one child per writer; each child runs $work and exits non-zero when an append failed. */
function concurrently(int $writers, callable $work): void
{
    $pids = [];
    for ($w = 0; $w < $writers; $w++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            exit($work($w) ? 0 : 1);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
        if (pcntl_wexitstatus($status) !== 0) {
            throw new RuntimeException('an append failed');
        }
    }
}

/** The reader: polls `id > cursor` like a feed does, inside the api container. */
const READER = <<<'PHP'
<?php
$store = new pq\Connection('host=eventstore dbname=app user=app password=app');
$cursor = (int) $store->exec('SELECT COALESCE(MAX(id), 0) FROM eventstore')->fetchRow(pq\Result::FETCH_ARRAY)[0];
$seen = [];
$stop = (string) getenv('STOP_FILE');
while (!file_exists($stop)) {
    foreach ($store->exec('SELECT id FROM eventstore WHERE id > ' . $cursor . ' ORDER BY id')->fetchAll(pq\Result::FETCH_ARRAY) as [$id]) {
        $seen[] = (int) $id;
        $cursor = (int) $id;
    }
    usleep(2000);
}
echo json_encode(['from' => $seen === [] ? null : $seen[0], 'seen' => $seen]);
PHP;

/** Starts the reader and returns a function that stops it and yields the ids it saw. */
function follow(string $compose): \Closure
{
    $stop = '/tmp/feed-order-stop-' . bin2hex(random_bytes(4));
    $cmd = "$compose exec -T -e STOP_FILE=$stop api php";
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], READER);
    fclose($pipes[0]);
    usleep(1_500_000); // the reader takes its start cursor before the first append

    return static function () use ($compose, $stop, $proc, $pipes): array {
        sh("$compose exec -T api touch $stop");
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        proc_close($proc);
        $result = json_decode($out, true) ?? throw new RuntimeException("reader failed: $out $err");

        return $result['seen'];
    };
}

/** @return list<int> */
function storedAfter(string $compose, int $after): array
{
    $out = sh("$compose exec -T eventstore psql -U app -d app -At -c 'SELECT id FROM eventstore WHERE id > $after ORDER BY id'");

    return array_map('intval', array_values(array_filter(explode("\n", trim($out)), static fn (string $line): bool => $line !== '')));
}

function psql(string $compose, string $sql): void
{
    sh("$compose exec -T eventstore psql -v ON_ERROR_STOP=1 -U app -d app", $sql);
}

/** @param list<int> $seen */
function verdict(string $name, string $compose, int $before, array $seen): bool
{
    $stored = storedAfter($compose, $before);
    $lost = array_values(array_diff($stored, $seen));
    if ($lost === [] && count($stored) > 0) {
        say(sprintf('%s: PASS - %d events stored, the reader saw every one', $name, count($stored)));

        return true;
    }
    say(sprintf('%s: FAIL - %d events stored, the reader never saw %s', $name, count($stored), json_encode($lost)));

    return false;
}

function maxId(string $compose): int
{
    return (int) trim(sh("$compose exec -T eventstore psql -U app -d app -At -c 'SELECT COALESCE(MAX(id), 0) FROM eventstore'"));
}

if (!in_array('--skip-gen', $argv, true)) {
    say('generating todo (symfony-postgres)');
    sh('rm -rf ' . escapeshellarg($app) . ' && mkdir -p ' . escapeshellarg($app));
    sh('ESDM_BIN=' . escapeshellarg("$repo/tools/esdm") . ' php ' . escapeshellarg("$repo/bin/esdmgen") . ' generate '
        . escapeshellarg($app) . ' --target symfony-postgres --model ' . escapeshellarg("$repo/examples/todo/model")
        . ' --out ' . escapeshellarg("$app/generated"));
    $spec = ConformanceParts::merged($stack, PROJECT);
    foreach ($spec['services'] as $name => &$service) {
        if ($name === 'api') {
            $service['ports'] = ['127.0.0.1:' . PORT . ':8000'];
        } else {
            unset($service['ports']);
        }
    }
    unset($service);
    file_put_contents("$stack/compose.yaml", json_encode($spec, JSON_THROW_ON_ERROR));
}

$ok = false;
try {
    say('booting on :' . PORT);
    sh("$compose down -v --remove-orphans");
    sh("$compose up -d --build --quiet-pull");
    $deadline = time() + 600;
    while (time() < $deadline && !str_contains(get('/health/ready'), '"ready"')) {
        sleep(1);
    }
    // the worker creates the schema and the hash chain; wait until both exist
    while (time() < $deadline) {
        try {
            if (str_contains(sh("$compose exec -T eventstore psql -U app -d app -At -c \"SELECT tgname FROM pg_trigger WHERE tgname = 'eventstore_hash_chain_v1'\""), 'eventstore_hash_chain_v1')) {
                break;
            }
        } catch (RuntimeException) {
        }
        sleep(1);
    }

    // hold: a trigger that fires before the hash chain sleeps after A's id is taken, while B appends
    psql($compose, "CREATE OR REPLACE FUNCTION feed_order_hold() RETURNS trigger AS \$f\$ BEGIN IF NEW.payload::text LIKE '%feed-order-hold%' THEN PERFORM pg_sleep(" . HOLD_SECONDS . "); END IF; RETURN NEW; END \$f\$ LANGUAGE plpgsql;\n"
        . "CREATE OR REPLACE TRIGGER eventstore_a_feed_order_hold BEFORE INSERT ON eventstore FOR EACH ROW EXECUTE FUNCTION feed_order_hold();\n");
    $before = maxId($compose);
    $stopReader = follow($compose);
    concurrently(2, static function (int $writer): bool {
        if ($writer === 1) {
            usleep(800_000); // B starts while A is held
        }
        [$status] = post('/tasks/add-task', ['title' => $writer === 0 ? 'feed-order-hold' : 'feed-order-b']);

        return $status === 200;
    });
    usleep(1_000_000);
    $hold = verdict('hold', $compose, $before, $stopReader());
    psql($compose, "DROP TRIGGER eventstore_a_feed_order_hold ON eventstore;\n");

    $before = maxId($compose);
    $stopReader = follow($compose);
    concurrently(16, static function (int $writer): bool {
        for ($i = 0; $i < 150; $i++) {
            if (post('/tasks/add-task', ['title' => "feed-order $writer-$i"])[0] !== 200) {
                return false;
            }
        }

        return true;
    });
    usleep(1_000_000);
    $bulk = verdict('bulk', $compose, $before, $stopReader());

    $ok = $hold && $bulk;
    say($ok ? 'PASS' : 'FAIL');
} catch (Throwable $e) {
    say('ERROR: ' . $e->getMessage());
} finally {
    if (!$keep) {
        sh("$compose down -v --remove-orphans --rmi local");
    }
}

exit($ok ? 0 : 1);
