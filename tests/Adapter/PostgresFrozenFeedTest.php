<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\StoreConnection;
use App\Shared\Subscription\Failure;
use PHPUnit\Framework\TestCase;

/**
 * A feed read on PostgreSQL ends at the client's read deadline (READ_DEADLINE_MS) when the server host
 * freezes mid-session: a server-side statement timeout never fires there. The test reaches PostgreSQL
 * through a relay it can freeze (bytes stop flowing, the sockets stay open). The boundary guard's reads
 * carry the same deadline. Runs in the app image.
 */
final class PostgresFrozenFeedTest extends TestCase
{
    private const RELAY = <<<'PHP'
        [$port, $host, $target, $flag] = array_slice($argv, 1);
        $server = stream_socket_server('tcp://127.0.0.1:' . $port);
        echo "ready\n";
        $pairs = [];
        while (true) {
            $read = [$server];
            foreach ($pairs as [$a, $b]) { $read[] = $a; $read[] = $b; }
            $none = null;
            if (@stream_select($read, $none, $none, 0, 100000) === 0) { continue; }
            foreach ($read as $socket) {
                if ($socket === $server) {
                    $client = stream_socket_accept($server);
                    $pairs[] = [$client, stream_socket_client('tcp://' . $host . ':' . $target)];
                    continue;
                }
                if (file_exists($flag)) { continue; }
                foreach ($pairs as [$a, $b]) {
                    if ($socket === $a || $socket === $b) {
                        $data = fread($socket, 65536);
                        if ($data !== '' && $data !== false) { fwrite($socket === $a ? $b : $a, $data); }
                    }
                }
            }
            if (file_exists($flag)) { usleep(100000); }
        }
        PHP;

    /** @var resource|null */
    private $relay = null;
    private string $flag = '';

    protected function tearDown(): void
    {
        if ($this->flag !== '') {
            @unlink($this->flag);
        }
        if (is_resource($this->relay)) {
            proc_terminate($this->relay, 9);
            proc_close($this->relay);
        }
    }

    /** Catches a feed read bounded only on the server: a frozen host held it for ever. */
    public function testAFeedReadOnAFrozenHostEndsAsTransientAtTheDeadline(): void
    {
        $store = $this->relayedStore();
        self::assertIsArray($store->after(-1, 10), 'the feed reads through the relay');

        touch($this->flag);
        [$error, $took] = self::timed(static fn () => $store->after(-1, 10));
        self::assertNotNull($error, sprintf('the read answered after %.1f s', $took));
        self::assertSame(Failure::TRANSIENT, Failure::classify($error), Failure::describe($error));
        // a fresh pool connection may end it earlier, at the connect timeout; the read deadline bounds it either way
        self::assertGreaterThan(StoreConnection::PG_CONNECT_TIMEOUT_MS / 1000 - 0.5, $took);
        self::assertLessThan(StoreConnection::READ_DEADLINE_MS / 1000 + 2.0, $took);

        unlink($this->flag);
        self::assertIsArray($store->after(-1, 10), 'the next read opens the feed again');
    }

    /** Catches the boundary guard's reads (head, instance events) left without a client deadline. */
    public function testTheBoundaryReadsOnAFrozenHostEndAsTransientAtTheDeadline(): void
    {
        $store = $this->relayedStore();
        self::assertGreaterThanOrEqual(-1, $store->position());
        self::assertIsArray($store->query(FrozenBoundary::class, ['loanId' => 'l-1']));

        touch($this->flag);
        foreach (['head' => static fn () => $store->position(), 'instance events' => static fn () => $store->query(FrozenBoundary::class, ['loanId' => 'l-1'])] as $read => $call) {
            [$error, $took] = self::timed($call);
            self::assertNotNull($error, sprintf('%s answered after %.1f s', $read, $took));
            self::assertSame(Failure::TRANSIENT, Failure::classify($error), $read . ': ' . Failure::describe($error));
            self::assertLessThan(StoreConnection::READ_DEADLINE_MS / 1000 + 2.0, $took, $read);
        }
    }

    /** @return array{0: \Throwable|null, 1: float} */
    private static function timed(\Closure $read): array
    {
        $began = microtime(true);
        try {
            $read();
            $error = null;
        } catch (\Throwable $e) {
            $error = $e;
        }

        return [$error, microtime(true) - $began];
    }

    private function relayedStore(): EventStore
    {
        $url = getenv('ESDM_TEST_PG_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (!is_string($url) || $url === '' || !is_string($autoload) || $autoload === '' || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('needs the app image and ESDM_TEST_PG_URL');
        }
        if (!class_exists(StoreConnection::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        (new EventStore(new StoreConnection($url), 'https://test'))->setup();

        $parts = (array) parse_url($url);
        $port = random_int(20000, 29999);
        $this->flag = sys_get_temp_dir() . '/esdm-frozen-' . $port;
        @unlink($this->flag);
        $this->relay = proc_open([PHP_BINARY, '-r', self::RELAY, '--', (string) $port, (string) $parts['host'], (string) ($parts['port'] ?? 5432), $this->flag], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($this->relay);
        self::assertSame("ready\n", fgets($pipes[1]));

        return new EventStore(new StoreConnection(sprintf('postgres://%s:%s@127.0.0.1:%d%s', $parts['user'], $parts['pass'] ?? '', $port, $parts['path'])), 'https://test');
    }
}

/** A boundary over one loan's events, enough for the store's instance read. */
final class FrozenBoundary
{
    public const TYPES = ['io.esdm.library.loan-opened.v1' => 'LoanOpened'];

    /** @return array<string, list<array<string, mixed>>> */
    public static function contains(array $keys): array
    {
        return ['io.esdm.library.loan-opened.v1' => [['payload' => ['loanId' => $keys['loanId']]]]];
    }

    public static function belongs(string $name, array $payload, array $keys): bool
    {
        return true;
    }
}
