<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\AppendQueue;
use App\Shared\EventStore\DomainEvent;
use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\PooledSql;
use App\Shared\EventStore\StoreConnection;
use App\Shared\EventStore\StoreServer;
use PHPUnit\Framework\TestCase;

/**
 * Group commit on PostgreSQL: the appends of many processes go through the container's store server,
 * which commits up to APPEND_BATCH of them in one transaction and one call, one batch in flight, each
 * with its own result. Runs in the app image against a real PostgreSQL.
 */
final class GroupCommitTest extends TestCase
{
    private const WRITERS = 64;

    private int $server = 0;
    private string $socket = '';

    protected function tearDown(): void
    {
        if ($this->server > 0) {
            posix_kill($this->server, SIGKILL);
            pcntl_waitpid($this->server, $status);
        }
        if ($this->socket !== '') {
            @unlink($this->socket);
        }
    }

    public function testConcurrentAppendsShareTransactionsAndEachAnswersForItself(): void
    {
        $url = $this->store();
        $run = bin2hex(random_bytes(4));
        $taken = '/gc/' . $run . '/taken';
        (new EventStore(new StoreConnection($url), 'https://test'))->append($taken, [new DomainEvent('io.test.made.v1', ['n' => 0])], 'c', EventStore::PRISTINE);
        $this->startServer($url);

        $go = sys_get_temp_dir() . '/esdm-gc-go-' . $run;
        $writers = [];
        for ($i = 0; $i < self::WRITERS; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                while (!file_exists($go)) {
                    usleep(1000);
                }
                $store = new EventStore(new StoreConnection($url, null, $this->socket), 'https://test');
                // the first writer asks for a subject that already holds events: only its own append is refused
                $subject = $i === 0 ? $taken : '/gc/' . $run . '/' . $i;
                try {
                    $store->append($subject, [new DomainEvent('io.test.made.v1', ['n' => $i]), new DomainEvent('io.test.made.v1', ['n' => -$i])], 'c', EventStore::PRISTINE);
                    $code = 'committed';
                } catch (\App\Shared\SubjectNotPristine) {
                    $code = 'refused';
                } catch (\Throwable $e) {
                    $code = $e::class . ': ' . $e->getMessage();
                }
                self::quit($go . '-' . $i, $code);
            }
            $writers[] = $pid;
        }
        touch($go);
        $codes = [];
        foreach ($writers as $i => $pid) {
            pcntl_waitpid($pid, $status);
            $codes[] = (string) @file_get_contents($go . '-' . $i);
            @unlink($go . '-' . $i);
        }
        @unlink($go);

        self::assertSame(array_fill(1, self::WRITERS - 1, 'committed'), array_slice($codes, 1, null, true), 'every other append commits');
        self::assertSame('refused', $codes[0], 'the refused append answers SUBJECT_NOT_PRISTINE');

        $pdo = $this->pdo($url);
        $rows = (int) $pdo->query("SELECT count(*) FROM eventstore WHERE subject LIKE '/gc/{$run}/%' AND subject <> '{$taken}'")->fetchColumn();
        self::assertSame(2 * (self::WRITERS - 1), $rows);
        $perTransaction = $pdo->query("SELECT count(*) AS n FROM eventstore WHERE subject LIKE '/gc/{$run}/%' AND subject <> '{$taken}' GROUP BY time")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertLessThan(self::WRITERS - 1, count($perTransaction), 'appends share transactions');
        self::assertLessThanOrEqual(2 * AppendQueue::APPEND_BATCH, max(array_map('intval', $perTransaction)), 'at most APPEND_BATCH appends per transaction');
        // one transaction shares one now(): the pair of one append stays together
        foreach ($pdo->query("SELECT subject, count(DISTINCT time) AS t FROM eventstore WHERE subject LIKE '/gc/{$run}/%' GROUP BY subject")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            self::assertSame(1, (int) $row['t'], $row['subject']);
        }
    }

    public function testCallsThroughTheServerAnswerAsTheStoreDoes(): void
    {
        $url = $this->store();
        $this->startServer($url);
        $store = new EventStore(new StoreConnection($url, null, $this->socket), 'https://test');
        $subject = '/gc/' . bin2hex(random_bytes(4)) . '/one';

        $store->append($subject, [new DomainEvent('io.test.made.v1', ['n' => 1.0, 'empty' => []])], 'c', EventStore::PRISTINE, [], null, 'cause-1');
        $events = iterator_to_array($store->load($subject), false);
        self::assertCount(1, $events);
        self::assertTrue($store->causedBy($subject, 'cause-1'));
        self::assertTrue($store->hasEvents($subject));
        self::assertGreaterThanOrEqual((int) $events[0]->id, $store->head());

        try {
            $store->append($subject, [new DomainEvent('io.test.made.v1', [])], 'c', EventStore::POPULATED, [], '0');
            self::fail('a moved subject is refused');
        } catch (\App\Shared\ConcurrencyViolation $e) {
            self::assertSame($subject, $e->subject);
        }
        $store->append($subject, [new DomainEvent('io.test.made.v1', [])], 'c', EventStore::POPULATED, [], (string) $events[0]->id);
        self::assertCount(2, iterator_to_array($store->load($subject), false));
    }

    public function testThePoolOpensAtMostItsSizeAndCallsWaitTheirTurn(): void
    {
        $url = $this->store();
        $pool = new PooledSql($url, 2);
        $started = microtime(true);
        $calls = [];
        for ($i = 0; $i < 6; $i++) {
            $calls[] = \Amp\async(static fn (): array => $pool->rows('SELECT pg_sleep(0.3)'));
        }
        \Amp\Future\await($calls);
        $took = microtime(true) - $started;

        self::assertSame(2, $pool->connections());
        self::assertGreaterThan(0.85, $took, 'six calls on two connections take three turns');
        self::assertLessThan(3.0, $took);
    }

    private function startServer(string $url): void
    {
        $this->socket = sys_get_temp_dir() . '/esdm-gc-' . bin2hex(random_bytes(4)) . '.sock';
        $pid = pcntl_fork();
        if ($pid === 0) {
            StoreServer::serve($this->socket, new EventStore(new StoreConnection($url), 'https://test'));
            self::quit(null, '');
        }
        $this->server = $pid;
        for ($i = 0; $i < 100 && !file_exists($this->socket); $i++) {
            usleep(20_000);
        }
        self::assertFileExists($this->socket);
    }

    /** A forked child ends without the parent's shutdown work (its inherited connections stay the parent's). */
    private static function quit(?string $file, string $code): never
    {
        if ($file !== null) {
            file_put_contents($file, $code);
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    private function store(): string
    {
        $url = getenv('ESDM_TEST_PG_URL');
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (!is_string($url) || $url === '' || !is_string($autoload) || $autoload === '' || !extension_loaded('pq') || !function_exists('pcntl_fork')) {
            self::markTestSkipped('needs the app image and ESDM_TEST_PG_URL');
        }
        if (!class_exists(StoreConnection::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        (new EventStore(new StoreConnection($url), 'https://test'))->setup();

        return $url;
    }

    private function pdo(string $url): \PDO
    {
        $parts = (array) parse_url($url);

        return new \PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], $parts['port'] ?? 5432, ltrim((string) $parts['path'], '/')), (string) $parts['user'], (string) ($parts['pass'] ?? ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }
}
