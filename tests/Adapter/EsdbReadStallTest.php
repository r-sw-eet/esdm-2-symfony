<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Subscription\Failure;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * A feed read on EventSourcingDB through the real client library gives up after the family's read
 * deadline (10 s) on a store that keeps the connection and sends nothing, and counts as transient.
 * Runs where `ESDM_TEST_ESDB_SDK` names the library's autoload file; skipped elsewhere.
 */
final class EsdbReadStallTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $router = '';

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->router !== '') {
            @unlink($this->router);
        }
    }

    /** Catches a feed read that waits on a silent store for the library's own 30 s, then halts on what is only an outage. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFeedReadOnASilentStoreEndsAsTransientAtTheDeadline(): void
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
        $url = $this->silentStore();
        $store = new \App\Shared\EventStore\EventStore(new \App\Shared\EventStore\StoreConnection($url, 'secret'), 'https://test');

        $began = microtime(true);
        $error = null;
        try {
            $store->after(-1, 10);
        } catch (\Throwable $e) {
            $error = $e;
        }
        $took = microtime(true) - $began;

        self::assertNotNull($error, sprintf('the read answered after %.1f s', $took));
        self::assertSame(Failure::TRANSIENT, \App\Shared\EventStore\EventStore::classify($error), Failure::describe($error));
        self::assertGreaterThan(9.5, $took, Failure::describe($error));
        self::assertLessThan(12.0, $took, Failure::describe($error));
    }

    /** Catches an observe stream the store ends with an error line or a 429, read as a refusal that counts toward a halt. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAStoreThatEndsTheStreamOrAnswers429IsOutOfReachForNow(): void
    {
        if (!function_exists('curl_multi_init')) {
            self::markTestSkipped('needs ext-curl');
        }
        $runtime = dirname(__DIR__, 2) . '/runtime/';
        foreach (['Shared/Subscription/TransientFailure', 'Stores/Esdb/StoreConnection', 'Stores/Esdb/EventStream'] as $file) {
            require_once $runtime . $file . '.php';
        }
        $answers = [
            'error line' => "header('Server: EventSourcingDB/1.6.0'); header('Content-Type: application/x-ndjson'); echo json_encode(['type' => 'error', 'payload' => ['error' => 'too many open streams']]) . \"\\n\";",
            '429' => "header('Server: EventSourcingDB/1.6.0'); http_response_code(429); echo 'slow down';",
        ];
        foreach ($answers as $what => $body) {
            $url = $this->store($body);
            $stream = new \App\Shared\EventStore\EventStream($url, 'secret');
            $stream->observe('/', -1);
            $error = null;
            try {
                for ($i = 0; $i < 50; $i++) {
                    $stream->take(10, 100);
                }
            } catch (\Throwable $e) {
                $error = $e;
            }
            self::assertInstanceOf(\App\Shared\Subscription\TransientFailure::class, $error, (string) $what);
            $this->tearDown();
            $this->server = null;
            $this->router = '';
        }
    }

    private function silentStore(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->router = (string) tempnam(sys_get_temp_dir(), 'silent-store');
        // the store answers, sends one event and then nothing at all, not even its heartbeat
        file_put_contents($this->router, <<<'PHP'
            <?php
            header('Server: EventSourcingDB/1.6.0');
            header('Content-Type: application/x-ndjson');
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            echo json_encode(['type' => 'event', 'payload' => ['specversion' => '1.0', 'id' => '0', 'time' => '2026-01-01T00:00:00Z', 'source' => 'https://test', 'subject' => '/t/0', 'type' => 'app.t.made', 'datacontenttype' => 'application/json', 'data' => [], 'hash' => 'h', 'predecessorhash' => 'p', 'traceparent' => null, 'tracestate' => null, 'signature' => null]]) . "\n";
            flush();
            for ($i = 0; $i < 400 && !connection_aborted(); $i++) {
                usleep(100_000);
            }
            PHP);
        return $this->serve($port);
    }

    private function store(string $body): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->router = (string) tempnam(sys_get_temp_dir(), 'store');
        file_put_contents($this->router, "<?php\n" . $body . "\n");

        return $this->serve($port);
    }

    private function serve(int $port): string
    {
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->router], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', $port) === false; $try++) {
            usleep(50_000);
        }

        return 'http://127.0.0.1:' . $port;
    }
}
