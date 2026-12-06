<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureRule;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * R6-7: a transport failure of EventSourcingDB on the feed (no answer to the request, a body cut off
 * mid-read) is an outage: the subscription retries, is never counted toward a halt and runs again.
 * Runs where `ESDM_TEST_ESDB_SDK` names the client library's autoload file; skipped elsewhere.
 */
final class EsdbTransportFailureTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $script = '';

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->script !== '') {
            @unlink($this->script);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testR6_7AFeedCutOnTheRequestAndTwiceMidBodyRetriesUncountedAndRunsAgain(): void
    {
        $store = $this->store($this->flakyStore());
        $rule = new FailureRule(null, static function (): void {
        }, static fn (): float => 0.0, static function (): void {
        });
        $rule->register('policy_t_1');

        $rows = null;
        $errors = [];
        for ($pass = 0; $pass < 6 && $rows === null; $pass++) {
            $rule->readOrHalt('policy_t_1', '-1', static function () use ($store, &$rows, &$errors): void {
                try {
                    $rows = $store->after(-1, 10);
                } catch (\Throwable $e) {
                    $errors[] = Failure::describe($e);

                    throw $e;
                }
            });
            $status = array_column($rule->statuses(), null, 'id')['policy_t_1'];
            self::assertSame(0, (int) $status['attempts'], 'a transport failure is never counted: ' . implode(' | ', $errors));
            self::assertNotSame('halted', $status['state']);
        }

        self::assertCount(3, $errors, 'the request and two bodies failed: ' . implode(' | ', $errors));
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertSame('running', array_column($rule->statuses(), null, 'id')['policy_t_1']['state']);
    }

    /** What the client library reports for each transport outcome: only TLS and a broken protocol count. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testR6_7TheStoreClassifiesByWhatFailed(): void
    {
        $this->store('');
        $prefix = 'Internal HttpClient: cURL handle execution failed with error: ';
        $kinds = [];
        foreach ([
            'Failed to connect to esdb port 3000 after 0 ms: Couldn\'t connect to server',
            'Recv failure: Connection reset by peer',
            'Send failure: Broken pipe',
            'Empty reply from server',
            'transfer closed with 900 bytes remaining to read',
            'transfer closed with outstanding read data remaining',
            'Connection died, tried 5 times before giving up',
            'OpenSSL SSL_read: Connection reset by peer, errno 104',
            'OpenSSL SSL_read: SSL_ERROR_SYSCALL, errno 0',
            'OpenSSL SSL_write: Broken pipe, errno 32',
            'OpenSSL SSL_connect: SSL_ERROR_SYSCALL in connection to esdb:3000',
            'SSL certificate problem: self-signed certificate',
            'Weird server reply',
            'Unsupported protocol',
        ] as $text) {
            $kinds[$text] = \App\Shared\EventStore\EventStore::classify(new \RuntimeException($prefix . $text)) === Failure::TRANSIENT;
        }
        self::assertSame([true, true, true, true, true, true, true, true, true, true, false, false, false, false], array_values($kinds), (string) json_encode($kinds));

        // the observe stream and the probe judge cURL's code: refused 7, send 55, recv 56, cut short 18, no reply 52, TLS close 80 are outages
        $codes = [];
        foreach ([7, 18, 52, 55, 56, 80, 35, 60, 8, 16, 92] as $code) {
            $codes[$code] = \App\Shared\EventStore\StoreConnection::transportOutage($code);
        }
        self::assertSame([7 => true, 18 => true, 52 => true, 55 => true, 56 => true, 80 => true, 35 => false, 60 => false, 8 => false, 16 => false, 92 => false], $codes);
    }

    private function store(string $url): \App\Shared\EventStore\EventStore
    {
        $sdk = getenv('ESDM_TEST_ESDB_SDK');
        if (!is_string($sdk) || !is_file($sdk) || !function_exists('curl_multi_init') || class_exists('Thenativeweb\\Eventsourcingdb\\Client', false)) {
            self::markTestSkipped('needs ESDM_TEST_ESDB_SDK, ext-curl and a process without the stand-in client');
        }
        require_once $sdk;
        $runtime = dirname(__DIR__, 2) . '/runtime/';
        foreach (['Shared/Subscription/TransientFailure', 'Shared/Subscription/Failure', 'Stores/Esdb/EventStream', 'Stores/Esdb/StoreConnection', 'Stores/Esdb/EventStore'] as $file) {
            require_once $runtime . $file . '.php';
        }

        return new \App\Shared\EventStore\EventStore(new \App\Shared\EventStore\StoreConnection($url === '' ? 'http://127.0.0.1:1' : $url, 'secret'), 'https://test');
    }

    /** A raw store: request 1 is closed unanswered, 2 and 3 end mid-body, from 4 on the whole answer comes. */
    private function flakyStore(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $line = json_encode(['type' => 'event', 'payload' => ['specversion' => '1.0', 'id' => '0', 'time' => '2026-01-01T00:00:00Z', 'source' => 'https://test', 'subject' => '/t/0', 'type' => 'app.t.made', 'datacontenttype' => 'application/json', 'data' => ['payload' => [], 'nimbusMeta' => ['correlationid' => 'c']], 'hash' => 'h', 'predecessorhash' => 'p', 'traceparent' => null, 'tracestate' => null, 'signature' => null]]) . "\n";
        $this->script = (string) tempnam(sys_get_temp_dir(), 'flaky-store');
        file_put_contents($this->script, '<?php
            $server = stream_socket_server("tcp://127.0.0.1:' . $port . '");
            $line = ' . var_export($line, true) . ';
            $head = "HTTP/1.1 200 OK\r\nServer: EventSourcingDB/1.6.0\r\nContent-Type: application/x-ndjson\r\nConnection: close\r\n";
            for ($n = 0; ($client = stream_socket_accept($server, 30)) !== false;) {
                $request = "";
                while (!str_contains($request, "\r\n\r\n") && !feof($client)) { $request .= fread($client, 8192); }
                if ($request === "") { fclose($client); continue; }
                $n++;
                if (preg_match("/Content-Length: (\\d+)/i", $request, $m)) { $body = substr($request, strpos($request, "\r\n\r\n") + 4); while (strlen($body) < (int) $m[1]) { $body .= fread($client, 8192); } }
                if ($n === 1) { fclose($client); continue; }
                if ($n <= 3) { fwrite($client, $head . "Content-Length: " . (strlen($line) + 500) . "\r\n\r\n" . substr($line, 0, 40)); fclose($client); continue; }
                fwrite($client, $head . "Content-Length: " . strlen($line) . "\r\n\r\n" . $line);
                fclose($client);
            }');
        $this->server = proc_open([PHP_BINARY, $this->script], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($try = 0; $try < 100 && ($probe = @fsockopen('127.0.0.1', $port)) === false; $try++) {
            usleep(50_000);
        }
        // the readiness probe sends no request, so the server does not count it
        if (is_resource($probe)) {
            fclose($probe);
        }

        return 'http://127.0.0.1:' . $port;
    }
}
