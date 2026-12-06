<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use PHPUnit\Framework\TestCase;

/**
 * /health reads its lists under the one deadline of its probes (1001 M16, D10): a read store that
 * answers the probe and then holds every list read must not keep the answer past Health::DEADLINE_MS.
 * Runs against a real MongoDB behind a proxy that holds the list reads (`ESDM_TEST_MONGO_URL`).
 */
final class HealthListDeadlineTest extends TestCase
{
    /** @var resource|null */
    private $proxy = null;

    protected function tearDown(): void
    {
        if ($this->proxy !== null) {
            proc_terminate($this->proxy);
            proc_close($this->proxy);
            $this->proxy = null;
        }
    }

    /** Catches lists read one after another, each with the whole deadline. */
    public function testListsTheStoreHoldsCostTheDeadlineOnceAndReadAsError(): void
    {
        $mongo = getenv('ESDM_TEST_MONGO_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (!is_string($mongo) || $mongo === '' || !is_string($autoload) || !is_file($autoload)) {
            self::markTestSkipped('needs ESDM_TEST_MONGO_URL and ESDM_TEST_MONGO_AUTOLOAD');
        }
        require_once $autoload;
        $target = (string) parse_url($mongo, PHP_URL_HOST) . ':' . (parse_url($mongo, PHP_URL_PORT) ?: 27017);
        $url = 'mongodb://' . $this->holdingProxy($target) . '/?directConnection=true';
        $name = 'health_' . bin2hex(random_bytes(3));
        $board = new \App\Shared\Ops\StatusBoard((new \MongoDB\Client($mongo))->selectDatabase($name), ['policy_a', 'policy_b'], ['loan', 'hold', 'fine']);

        $began = microtime(true);
        iterator_to_array((new \MongoDB\Client($url))->selectDatabase($name)->listCollectionNames());
        $report = $board->reportWithin(['eventStore' => 'OK', 'readStore' => 'OK'], \App\Shared\Ops\HealthController::handles($url, $name, $began));
        $took = microtime(true) - $began;

        self::assertSame(['ERROR', 'ERROR'], [$report['status']['subscriptions'], $report['status']['processes']]);
        self::assertLessThan(\App\Shared\Ops\Health::DEADLINE_MS / 1000 + 0.3, $took, 'the answer came after the deadline');
    }

    /** A proxy to the store that passes the handshake and the probe and holds every find from then on. */
    private function holdingProxy(string $target): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $code = <<<'PHP'
            [$listen, $target] = [$argv[1], $argv[2]];
            $server = stream_socket_server('tcp://' . $listen);
            $pairs = [];
            while (true) {
                $read = [$server];
                foreach ($pairs as [$a, $b]) { $read[] = $a; $read[] = $b; }
                $w = $e = null;
                if (@stream_select($read, $w, $e, 1) < 1) continue;
                foreach ($read as $s) {
                    if ($s === $server) {
                        $pairs[] = [stream_socket_accept($server), stream_socket_client('tcp://' . $target), false];
                        continue;
                    }
                    foreach ($pairs as $i => [$a, $b]) {
                        if ($s !== $a && $s !== $b) continue;
                        $data = fread($s, 65536);
                        if ($data === '' || $data === false) { unset($pairs[$i]); break; }
                        if ($s === $a && str_contains($data, 'find')) $pairs[$i][2] = true;
                        if ($s === $a && !$pairs[$i][2]) fwrite($b, $data);
                        if ($s === $b) fwrite($a, $data);
                    }
                }
            }
            PHP;
        $this->proxy = proc_open([PHP_BINARY, '-r', $code, '127.0.0.1:' . $port, $target], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', $port) === false; $try++) {
            usleep(50_000);
        }

        return '127.0.0.1:' . $port;
    }
}
