<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use Esdm\Generator\Tests\Live\App;
use Esdm\Generator\Tests\Live\Stores;
use PHPUnit\Framework\TestCase;

/** Each failure is thrown by the real driver: PostgreSQL raises the state, MongoDB fails by a fail point, sockets break. */
final class ClassifyVectorsTest extends TestCase
{
    private const TLS = ['tls-closed-by-peer', 'tls-handshake', 'tls-certificate', 'tls-version'];

    private const BODY = <<<'PHP'
    use App\Shared\EventStore\DomainEvent;
    use App\Shared\EventStore\EventStore;
    use App\Shared\EventStore\PooledSql;
    use App\Shared\EventStore\StoreConnection;
    use App\Shared\Subscription\Failure;
    use MongoDB\Client;
    $pg = $input['target'] === 'symfony-postgres';
    $caught = static function (Closure $call): Throwable {
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        }
        throw new LogicException('the call did not fail');
    };
    $store = static fn (string $url): EventStore => new EventStore($pg ? new StoreConnection($url) : new StoreConnection($url, 't'), 'https://it');
    $children = [];
    // serves one connection at a time in a child, which ends with the test
    $serve = static function (Closure $answer, string $scheme = 'tcp', array $ssl = []) use (&$children): int {
        $server = stream_socket_server($scheme . '://127.0.0.1:0', $code, $text, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => $ssl]));
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $pid = pcntl_fork();
        if ($pid === 0) {
            while (true) {
                $connection = @stream_socket_accept($server, 60);
                if ($connection !== false) {
                    $answer($connection);
                    @fclose($connection);
                }
            }
        }
        $children[] = $pid;
        fclose($server);
        return $port;
    };
    $alert = static fn (int $code): string => pack('CCCnCC', 21, 3, 3, 2, 2, $code);
    $transport = static function (string $failure) use ($pg, $input, $serve, $alert, $caught, $store): array {
        if ($failure === 'connection-refused') {
            $free = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr(strrchr(stream_socket_get_name($free, false), ':'), 1);
            fclose($free);
        } elseif ($failure === 'tls-certificate') {
            $port = $serve(static fn ($c) => usleep(1000), 'ssl', ['local_cert' => $input['cert'], 'verify_peer' => false]);
        } else {
            $port = $serve(static function ($c) use ($failure, $alert): void {
                if ($failure === 'connection-reset') {
                    usleep(50_000); // closed while bytes wait unread, which sends a reset
                    return;
                }
                fread($c, 65536);
                if ($failure === 'timeout') {
                    sleep(60);
                }
                fwrite($c, match ($failure) {
                    'tls-handshake' => $alert(40),
                    'tls-version' => $alert(70),
                    'malformed-http' => "NOT HTTP AT ALL\r\n\r\n",
                    'body-ends-early' => "HTTP/1.1 200 OK\r\ncontent-length: 500\r\n\r\n{\"type\":\"ev",
                    default => '',
                });
                if ($failure !== 'broken-pipe') {
                    usleep(20_000);
                }
            });
        }
        $url = $pg ? 'postgresql://u:p@127.0.0.1:' . $port . '/x' : (in_array($failure, $input['tls'], true) ? 'https' : 'http') . '://127.0.0.1:' . $port;
        if ($failure === 'broken-pipe') {
            return [$caught(static fn () => $store($url)->append('/a/1', [new DomainEvent('t', ['x' => str_repeat('x', 20_000_000)])], 'c'))];
        }
        // a command's read, and on PostgreSQL the feed's, which is another driver
        $calls = [static fn () => iterator_to_array($store($url)->load('/a/1'))];
        if ($pg) {
            $calls[] = static fn () => $store($url)->after(-1, 1);
        }
        return array_map($caught, $calls);
    };
    $raise = static fn (string $state): string => "DO \$\$ BEGIN RAISE EXCEPTION USING ERRCODE = '" . $state . "', MESSAGE = 'm'; END \$\$";
    $mongo = static function (array $i) use ($caught): Throwable {
        $client = new Client(getenv('MONGO_URL'), ['appName' => 'classify', 'retryReads' => false, 'retryWrites' => false]);
        if ($i['code'] === 121) {
            // a fail point cannot make this one, a rule of the collection does
            $database = $client->selectDatabase(getenv('MONGO_DB'));
            $database->dropCollection('strict');
            $database->createCollection('strict', ['validator' => ['b' => ['$exists' => true]]]);
            return $caught(static fn () => $database->selectCollection('strict')->insertOne(['a' => 1]));
        }
        $data = ['failCommands' => ['insert'], 'errorCode' => $i['code'], 'appName' => 'classify'] + ($i['labels'] === [] ? [] : ['errorLabels' => $i['labels']]);
        $client->selectDatabase('admin')->command(['configureFailPoint' => 'failCommand', 'mode' => ['times' => 1], 'data' => $data]);
        return $caught(static fn () => $client->selectDatabase(getenv('MONGO_DB'))->selectCollection('c')->insertOne(['a' => 1]));
    };
    $exhausted = static function (string $of) use ($caught): Throwable {
        if ($of === 'mongodb') {
            // the driver of PHP has no pool: a call waits for a server to select instead
            return $caught(static fn () => (new Client('mongodb://127.0.0.1:1', ['serverSelectionTimeoutMS' => 100]))->selectDatabase('x')->command(['ping' => 1]));
        }
        $pool = new PooledSql(getenv('DATABASE_URL'), 1);
        Amp\async(static fn () => $pool->rows('SELECT pg_sleep(1)'))->ignore();
        Amp\delay(0.1);
        return $caught(static fn () => $pool->rows('SELECT 1', [], 200));
    };
    $refusals = [
        'ILLEGAL_TRANSITION' => static fn () => new App\Shared\IllegalTransition('c', 's'),
        'GUARD_VIOLATION' => static fn () => new App\Shared\GuardViolation('c', 'g'),
        'INVARIANT_VIOLATION' => static fn () => new App\Shared\InvariantViolation('c', 'b', 'i'),
        'CONCURRENT_WRITE' => static fn () => new App\Shared\InvariantViolation('c', 'b', null),
        'SUBJECT_NOT_PRISTINE' => static fn () => new App\Shared\SubjectNotPristine('/a/1'),
        'INVALID_ID' => static fn () => new App\Shared\InvalidId(),
        'INVALID_INPUT' => static fn () => new InvalidArgumentException('m'),
        'SCHEMA_MISMATCH' => static fn () => new App\Shared\EventStore\SchemaMismatch('t', 'm'),
        'CONCURRENCY_CONFLICT' => static fn () => new App\Shared\ConcurrencyViolation('/a/1'),
    ];
    $build = static function (array $i) use (&$build, $pg, $serve, $transport, $raise, $mongo, $exhausted, $refusals, $caught, $store): array {
        switch ($i['source']) {
            case 'postgresql':
                $connection = new StoreConnection(getenv('DATABASE_URL'));
                return [
                    $caught(static fn () => $connection->bounded()->rows($raise($i['sqlstate']))),
                    $caught(static fn () => (new PooledSql(getenv('DATABASE_URL'), 1))->rows($raise($i['sqlstate']))),
                ];
            case 'pool':
                return [$exhausted($i['store'])];
            case 'mongodb':
                return [$mongo($i)];
            case 'eventsourcingdb':
                $body = isset($i['code'])
                    ? json_encode(['type' => 'error', 'data' => ['code' => 'https://docs.eventsourcingdb.io/errors/' . $i['code'], 'description' => 'm', 'details' => new stdClass()]]) . "\n" . '{"type":"end","data":{}}' . "\n"
                    : $i['body'];
                $port = $serve(static function ($c) use ($i, $body): void {
                    fread($c, 65536);
                    fwrite($c, sprintf("HTTP/1.1 %d X\r\ncontent-length: %d\r\nconnection: close\r\n\r\n%s", $i['status'], strlen($body), $body));
                });
                $url = 'http://127.0.0.1:' . $port;
                // the raw refusal: load and append turn some codes into a refusal of the app
                return [
                    $caught(static fn () => $store($url)->head()),
                    $caught(static fn () => (new StoreConnection($url, 't'))->write('/api/v2/data/write-events', ['events' => []])),
                ];
            case 'transport':
                return $transport($i['failure']);
            case 'app':
                return [$refusals[$i['errorCode']]()];
            case 'wrapped':
                return array_map(static function (Throwable $e) use ($i): Throwable {
                    for ($n = 0; $n < $i['links']; $n++) {
                        $e = new RuntimeException('around it', 0, $e);
                    }
                    return $e;
                }, $build($i['root']));
            default:
                return [new RuntimeException($i['message'])];
        }
    };
    $names = ['transient' => 'transient', 'refusal' => 'final', 'misconfigured' => 'misconfigured', 'fatal' => 'counted'];
    try {
        return array_map(static function (array $i) use ($build, $names): array {
            $errors = $build($i);
            return [
                'values' => array_values(array_unique(array_map(static fn (Throwable $e): string => $names[Failure::classify($e)->value], $errors))),
                'told' => array_map(Failure::describe(...), $errors),
            ];
        }, $input['cases']);
    } finally {
        foreach ($children as $pid) {
            posix_kill($pid, SIGKILL);
        }
    }
    PHP;

    // blueprint-test: V.classify
    public function testEveryFailureByWhatItsDriverThrows(): void
    {
        $suite = Vectors::load('classify');
        $foreign = [
            App::ESDB => static fn (array $i): bool => ($i['root'] ?? $i)['source'] === 'postgresql' || ($i['store'] ?? null) === 'postgresql',
            App::POSTGRES => static fn (array $i): bool => $i['source'] === 'eventsourcingdb' || in_array($i['failure'] ?? null, [...self::TLS, 'malformed-http', 'body-ends-early'], true),
        ];
        $asked = [];
        foreach (App::TARGETS as $target) {
            $cases = array_values(array_filter($suite['cases'], static fn (array $c): bool => !$foreign[$target]($c['input'])));
            $env = ['MONGO_URL' => Stores::variable('ESDM_IT_MONGO_URL'), 'MONGO_DB' => 'it_classify', 'DATABASE_URL' => str_replace('postgres://', 'postgresql://', Stores::variable('ESDM_IT_POSTGRES_URL'))];
            $cert = self::certificate();
            $answers = App::once(App::files('library', $target), $target, self::BODY, ['target' => $target, 'tls' => self::TLS, 'cert' => $cert, 'cases' => array_column($cases, 'input')], $env);
            unlink($cert);
            $wrong = [];
            foreach ($cases as $n => $case) {
                if ($answers[$n]['values'] !== [$case['expect']['value']]) {
                    $wrong[$target . ' ' . $case['id']] = $answers[$n];
                }
                $asked[$case['id']] = true;
            }
            self::assertSame([], $wrong);
        }
        self::assertCount(count($suite['cases']), $asked);
    }

    private static function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $request = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1), $certificate);
        openssl_pkey_export($key, $private);
        $path = sys_get_temp_dir() . '/esdm-cert-' . bin2hex(random_bytes(6)) . '.pem';
        file_put_contents($path, $certificate . $private);

        return $path;
    }
}
