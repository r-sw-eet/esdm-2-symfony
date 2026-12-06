<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Subscription\Failure;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * EventSourcingDB is known by its answer to verify-api-token (the `type` every SDK reads), never by a
 * response header: a stranger that answers 200 is misconfigured, a proxy's 503 is an outage.
 * The calls run through the real client library where `ESDM_TEST_ESDB_SDK` names its autoload file.
 */
final class EsdbProbeTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $router = '';

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        if ($this->router !== '') {
            @unlink($this->router);
        }
    }

    /** Catches a probe that trusts a header or a bare 200, and a call that reads a proxy's 503 as a misconfiguration. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheAnswerOfTheStoreTellsWhatItIs(): void
    {
        $url = $this->load();
        $verified = '{"specversion":"1.0","type":"io.eventsourcingdb.api.api-token-verified","data":{}}';
        $answers = [
            'stranger' => [200, 'text/plain', 'ok'],
            'store' => [200, 'application/json', $verified],
            'proxy' => [503, 'text/html', '<html>Service Unavailable</html>'],
            'denied' => [401, 'text/plain', 'unauthorized'],
            'odd' => [200, 'application/json', '{"type":"something.else"}'],
        ];
        file_put_contents($this->router, '<?php $answers = ' . var_export($answers, true) . ';' . <<<'PHP'
            $which = explode('/', trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[0];
            [$status, $type, $body] = $answers[$which];
            http_response_code($status);
            header('Content-Type: ' . $type);
            echo $body;
            PHP);

        $kind = function (string $which, string $call) use ($url): string {
            $store = new \App\Shared\EventStore\EventStore(new \App\Shared\EventStore\StoreConnection($url . '/' . $which, 'secret'), 'https://test');
            try {
                $call === 'probe' ? $store->probe() : $store->head();

                return 'passed';
            } catch (\Throwable $e) {
                $verdict = \App\Shared\EventStore\EventStore::classify($e, $call !== 'probe');

                return $verdict === null ? 'unclassified: ' . $e::class . ' ' . $e->getMessage() : $verdict->value;
            }
        };
        self::assertSame(Failure::MISCONFIGURED->value, $kind('stranger', 'probe'), 'a 200 that is not the token answer');
        self::assertSame(Failure::MISCONFIGURED->value, $kind('odd', 'probe'), 'JSON of another type');
        self::assertSame('passed', $kind('store', 'probe'), 'the token answer without the store\'s header');
        self::assertSame(Failure::TRANSIENT->value, $kind('proxy', 'probe'), 'a proxy\'s 503 at boot is an outage');
        self::assertSame(Failure::MISCONFIGURED->value, $kind('denied', 'probe'));
        self::assertSame(Failure::TRANSIENT->value, $kind('proxy', 'call'), 'a proxy\'s 503 after boot is an outage');

        $answers = static fn (string $which): bool => (new \App\Shared\EventStore\StoreConnection($url . '/' . $which, 'secret'))->answers(2_000);
        self::assertSame([true, false, false], [$answers('store'), $answers('stranger'), $answers('proxy')], '/health reads the token answer too');
    }

    /** Catches a probe that fails the real store or lets a wrong token pass. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheProbePassesOnTheRealStoreAndNamesAWrongTokenMisconfigured(): void
    {
        $esdb = getenv('ESDM_TEST_ESDB_URL');
        $token = getenv('ESDM_TEST_ESDB_TOKEN');
        if (!is_string($esdb) || $esdb === '' || !is_string($token)) {
            self::markTestSkipped('needs ESDM_TEST_ESDB_URL and ESDM_TEST_ESDB_TOKEN');
        }
        $this->load();
        $verdict = static function (string $token) use ($esdb): string {
            try {
                (new \App\Shared\EventStore\EventStore(new \App\Shared\EventStore\StoreConnection($esdb, $token), 'https://test'))->probe();

                return 'passed';
            } catch (\Throwable $e) {
                return \App\Shared\EventStore\EventStore::classify($e, false)?->value ?? 'unclassified';
            }
        };
        self::assertSame(['passed', Failure::MISCONFIGURED->value], [$verdict($token), $verdict('not-the-token')]);
    }

    /** The real client library and the EventSourcingDB store of the runtime; a stand-in server for the answers. */
    private function load(): string
    {
        $sdk = getenv('ESDM_TEST_ESDB_SDK');
        if (!is_string($sdk) || !is_file($sdk) || !function_exists('curl_multi_init') || class_exists('Thenativeweb\\Eventsourcingdb\\Client', false)) {
            self::markTestSkipped('needs ESDM_TEST_ESDB_SDK, ext-curl and a process without the stand-in client');
        }
        require_once $sdk;
        $runtime = dirname(__DIR__, 2) . '/runtime/';
        foreach (['Shared/Subscription/TransientFailure', 'Shared/Subscription/FailureKind', 'Shared/Subscription/Failure', 'Stores/Esdb/EventStream', 'Stores/Esdb/StoreConnection', 'Stores/Esdb/EventStore'] as $file) {
            require_once $runtime . $file . '.php';
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $this->router = (string) tempnam(sys_get_temp_dir(), 'probe-store');
        file_put_contents($this->router, '<?php');
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->router], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', $port) === false; $try++) {
            usleep(50_000);
        }

        return 'http://127.0.0.1:' . $port;
    }
}
