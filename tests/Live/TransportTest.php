<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** A subscription whose store or handler breaks in ways the failure rule has to tell apart. */
final class TransportTest extends LiveTestCase
{
    private const HELPERS = <<<'PHP'
    $stored = array_map(static fn (int $n): array => ['type' => 'event', 'data' => ['specversion' => '1.0', 'id' => (string) $n, 'source' => 'https://it', 'subject' => '/row/' . $n, 'type' => 'test.row.a', 'time' => '2026-01-01T00:00:00.000000000Z', 'datacontenttype' => 'application/json', 'data' => ['payload' => ['n' => $n]], 'hash' => '0', 'predecessorhash' => '0']], [1, 2, 3]);
    /** A store that breaks its feed requests as the plan says, then works. */
    $serve = static fn (array $plan): string => standIn(static function (Wire $wire, array $asked) use ($stored, $plan): void {
        if ($asked['path'] !== '/api/v2/data/observe-events') {
            answerRead($wire, $asked, $stored);
            return;
        }
        $from = json_decode($asked['body'], true)['options']['lowerBound'] ?? null;
        $pending = array_values(array_filter($stored, static fn (array $e): bool => $from === null || (int) $e['data']['id'] > (int) $from['id']));
        $step = $plan[nth('feed') - 1] ?? 'ok';
        $part = '{"type":"ev';
        if ($step === 'drop') {
            $wire->write('HTTP/1.1 2');
            return;
        }
        if ($step === 'garbage') {
            $wire->write("NOT HTTP AT ALL\r\n\r\n");
            return;
        }
        if ($step === 'eof') {
            $wire->write("HTTP/1.1 200 OK\r\nconnection: close\r\n\r\n" . json_encode($pending[0] ?? ['type' => 'heartbeat']) . "\n" . $part);
            return;
        }
        $wire->open();
        if ($step === 'cut') {
            $wire->line($pending[0] ?? ['type' => 'heartbeat', 'data' => (object) []]);
            $wire->write(dechex(strlen($part)) . "\r\n" . $part . "\r\n");
            usleep(20_000);
            return;
        }
        foreach ($pending as $event) {
            $wire->line($event);
        }
        while (true) {
            usleep(500_000);
            $wire->line(['type' => 'heartbeat', 'data' => (object) []]);
        }
    });
    /** TLS before a server without it. PostgreSQL asks for it inside its own protocol first. */
    $secured = static function (string $url, string $cert): string {
        $at = parse_url($url);
        $server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(['ssl' => ['local_cert' => $cert, 'verify_peer' => false]]));
        $name = stream_socket_get_name($server, false);
        Kit\beside(static function () use ($server, $at): void {
            pcntl_signal(SIGCHLD, SIG_IGN);
            while (true) {
                $client = @stream_socket_accept($server, 3600);
                if ($client === false || Kit\fork() !== 0) {
                    $client === false || fclose($client);
                    continue;
                }
                fclose($server);
                if ($at['scheme'] !== 'http') {
                    fread($client, 8);
                    fwrite($client, 'S');
                }
                if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                    return;
                }
                note('secured');
                $inner = stream_socket_client('tcp://' . $at['host'] . ':' . $at['port']);
                stream_set_blocking($client, false);
                while (true) {
                    $read = [$client, $inner];
                    $none = null;
                    stream_select($read, $none, $none, 60);
                    foreach ($read as $from) {
                        $to = $from === $client ? $inner : $client;
                        $chunk = fread($from, 65_536);
                        if ($chunk === '' || $chunk === false) {
                            if (feof($from)) {
                                return;
                            }
                            continue;
                        }
                        for ($done = 0; $done < strlen($chunk);) {
                            $done += (int) @fwrite($to, substr($chunk, $done));
                        }
                    }
                }
            }
        });
        return str_replace([$at['scheme'] . '://', $at['host'] . ':' . $at['port']], [$at['scheme'] === 'http' ? 'https://' : 'postgresql://', $name], $url);
    };
    /** Runs FEED3 and tells what was handled and which states were shown. */
    $follow = static function (?Closure $breaks = null): array {
        $pid = subscribe(static fn (StoredEvent $e) => note('event ' . $e->id), ['speed' => 5]);
        $states = [];
        $attempts = 0;
        $look = static function () use (&$states, &$attempts): array {
            $status = status();
            $states[$status['state']] = true;
            $attempts = max($attempts, $status['attempts']);
            return $status;
        };
        if ($breaks !== null) {
            $breaks($look);
        }
        $last = until(static function () use ($look): ?array {
            $status = $look();
            return $status['state'] === 'halted' || ($status['state'] === 'running' && $status['position'] === 3) ? $status : null;
        }, 40_000);
        stop($pid);
        $handled = array_values(array_unique(preg_grep('/^event/', noted())));
        sort($handled);
        return ['handled' => $handled, 'retried' => isset($states['retrying']), 'attempts' => $attempts, 'state' => $last['state'], 'position' => $last['position']];
    };
    $ensure = static fn () => stored()->ensure([SUBSCRIPTION => 'beginning'], static fn (): ?int => null);
    /** The feed of PostgreSQL through a proxy: a read dropped, then two answers that break off after a row. */
    $broken = static function (Closure $front) use ($follow): array {
        feed3();
        $proxy = new Proxy(getenv('DATABASE_URL'));
        $proxy->arm('eventstore', 'close');
        env('DATABASE_URL', $front($proxy->url));
        return $follow(static function (Closure $look) use ($proxy): void {
            $hit = static fn (int $n) => until(static function () use ($proxy, $look, $n): bool { $look(); clearstatcache(); return $proxy->hits() >= $n; });
            $hit(1);
            $proxy->breakAfterRow(1);
            $hit(2);
            $proxy->breakAfterRow(1);
            $hit(3);
        });
    };

    PHP;

    private const FOLLOWED = ['handled' => ['event 1', 'event 2', 'event 3'], 'retried' => true, 'attempts' => 0, 'state' => 'running', 'position' => 3];

    /** @return array<string, array{0: list<string>}> */
    public static function breaks(): array
    {
        return ['a request dropped and a body cut off twice' => [['drop', 'cut', 'cut']], 'a body that ends in the middle of a line, twice' => [['eof', 'eof']]];
    }

    // blueprint-test: R6-7.feed-transport-failure-is-transient
    /** @param list<string> $plan */
    #[DataProvider('breaks')]
    public function testATransportFailureOfTheFeedNeverCounts(array $plan): void
    {
        self::assertSame(self::FOLLOWED + ['feeds' => true], self::inApp(App::ESDB, self::HELPERS . <<<'PHP'
        $ensure();
        env('ESDB_URL', $serve($input));
        return $follow() + ['feeds' => count(array_keys(noted(), 'feed', true)) > count($input)];
        PHP, $plan));
    }

    // blueprint-test: R6-7.feed-transport-failure-is-transient
    public function testATransportFailureOfThePostgresFeedNeverCounts(): void
    {
        self::assertSame(self::FOLLOWED, self::inApp(App::POSTGRES, self::HELPERS . 'return $broken(static fn (string $url): string => $url);'));
    }

    // blueprint-test: R6-7.tls-peer-close-is-transient
    #[DataProvider('targets')]
    public function testAPeerThatClosesUnderTlsIsAnOutage(string $target): void
    {
        self::assertSame([self::FOLLOWED, true], self::overTls($target, true, $target === App::ESDB
            ? '$ensure(); env("ESDB_URL", $secured($serve(["drop", "cut", "cut"]), $input)); $got = $follow();'
            : '$got = $broken(static fn (string $url): string => $secured($url, $input) . "?sslmode=verify-full");'));
    }

    // blueprint-test: R6-7.feed-protocol-violation-counts
    public function testAnAnswerThatIsNotHttpCounts(): void
    {
        self::assertSame(['handled' => [], 'retried' => true, 'attempts' => 3, 'state' => 'halted', 'position' => null], self::inApp(App::ESDB, self::HELPERS . <<<'PHP'
        $ensure();
        env('ESDB_URL', $serve(['garbage', 'garbage', 'garbage', 'garbage']));
        return $follow();
        PHP));
    }

    // blueprint-test: R6-7.feed-protocol-violation-counts
    public function testACertificateTheClientDoesNotTrustCounts(): void
    {
        self::assertSame(
            [['handled' => [], 'retried' => true, 'attempts' => 3, 'state' => 'halted', 'position' => null], false],
            self::overTls(App::ESDB, false, '$ensure(); env("ESDB_URL", $secured($serve([]), $input)); $got = $follow();'),
        );
    }

    public function testAConnectionCutWhileTheFeedWaitsIsAnOutage(): void
    {
        self::assertSame(['transient', 'read again'], self::inApp(App::POSTGRES, <<<'PHP'
        store()->setup();
        $reader = Kit\connection()->bounded();
        $reader->wait('it', 10);
        $mine = $reader->rows('SELECT pg_backend_pid() AS pid')[0]['pid'];
        $pid = Kit\beside(static function () use ($mine): void {
            usleep(500_000);
            Kit\connection()->bounded()->rows('SELECT pg_terminate_backend($1)', [$mine]);
        });
        $first = 'no failure';
        try {
            $reader->wait('it', 5_000);
        } catch (Throwable $e) {
            $first = strtolower(App\Shared\Subscription\Failure::classify($e)->name);
        }
        pcntl_waitpid($pid, $status);
        return [$first, $reader->wait('it', 10) ? 'read again' : 'slept'];
        PHP));
    }

    public function testAHostOfPostgresThatDoesNotResolveIsKnown(): void
    {
        self::assertTrue(self::inApp(App::POSTGRES, <<<'PHP'
        try {
            (new App\Shared\EventStore\DeadlineConnection('postgresql://app:app@no-such-host.invalid:5432/app'))->rows('SELECT 1');
        } catch (Throwable $e) {
            return App\Shared\Subscription\Failure::isUnresolvedHost($e);
        }
        return false;
        PHP));
    }

    /** A setting of DATABASE_URL that asks for TLS is kept: a store without it is not used. */
    public function testAUrlThatAsksForTlsNeverTalksWithoutIt(): void
    {
        self::assertSame(['passes', true], self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        $url = getenv('DATABASE_URL');
        $judge = static function (string $mode) use ($url): string {
            env('DATABASE_URL', $url . '?sslmode=' . $mode);
            return judge(static fn () => store()->head())[0];
        };
        return [$judge('disable'), $judge('require') !== 'passes'];
        PHP));
    }

    // blueprint-test: R6-4.stray-interrupt-is-transient
    #[DataProvider('targets')]
    public function testACancelThatIsNoShutdownIsRetriedAndNeverCounted(string $target): void
    {
        self::assertSame([['1' => 1, '2' => 4, '3' => 1], 3, 'running', 0, 0], self::inApp($target, <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e): void {
            note('attempts ' . status()['attempts']);
            if (nth('run ' . $e->id) <= 3 && $e->id === '2') {
                throw new Amp\CancelledException();
            }
        }, ['speed' => 20]);
        $last = untilState('running', 3);
        stop($pid);
        $runs = array_count_values(str_replace('run ', '', preg_grep('/^run/', noted())));
        ksort($runs);
        $most = max(array_map(static fn (string $line): int => (int) substr($line, 9), preg_grep('/^attempts/', noted())));
        return [$runs, $last['position'], $last['state'], $last['attempts'], $most];
        PHP));
    }

    // blueprint-test: R6-4.escaped-failure-closes-its-event
    #[DataProvider('targets')]
    public function testAFailureWhoseReadingThrowsStillClosesItsEventAsHalted(string $target): void
    {
        self::assertSame([3, 'halted', '2', 'unreadable error', 1, true], self::inApp($target, self::UNREADABLE . <<<'PHP'
        feed3();
        $pid = subscribe(static function (StoredEvent $e) use ($unreadable): void {
            if ($e->id !== '2') {
                return;
            }
            if (nth('run') === 3) {
                // the store refuses the halt itself with an error that is no outage, twice
                failMongo(['update'], 2, ['errorCode' => 2, 'appName' => 'worker']);
            }
            throw $unreadable();
        }, ['speed' => 20, 'key' => static fn (): string => 'one']);
        $halted = untilState('halted');
        usleep(300_000);
        $alive = posix_kill($pid, 0);
        stop($pid);
        return [count(noted()), $halted['state'], $halted['event_id'], $halted['error'], stored()->load(SUBSCRIPTION), $alive];
        PHP));
    }

    // blueprint-test: P1002-10.three-real-read-failures-halt
    #[DataProvider('targets')]
    public function testAReadTheStoreRefusesThreeTimesHaltsAtTheCursor(string $target): void
    {
        self::assertSame([['halted', 3, 'start', 'read-after'], ['halted', 3, '5', 'read-after']], self::inApp($target, <<<'PHP'
        prepare();
        if (Kit\onPostgres()) {
            change('ALTER TABLE eventstore RENAME COLUMN subject TO other');
        } else {
            env('ESDB_URL', standIn(static fn (Wire $wire) => $wire->send(400, 'invalid request')));
        }
        $first = subscribe(static fn () => null, ['speed' => 20]);
        $seen = [untilState('halted')];
        stop($first);
        stored()->ensure(['rows_2' => 'beginning'], static fn (): ?int => null);
        stored()->save(['rows_2' => ['position' => 5]]);
        $second = subscribe(static fn () => null, ['speed' => 20, 'id' => 'rows_2']);
        $seen[] = until(static fn (): ?array => status('rows_2')['state'] === 'halted' ? status('rows_2') : null);
        stop($second);
        return array_map(static fn (array $s): array => [$s['state'], $s['attempts'], $s['event_id'], $s['event_type']], $seen);
        PHP));
    }

    // blueprint-test: R7-8.halted-read-is-retried-never-skipped
    #[DataProvider('targets')]
    public function testAHaltedReadIsRetriedAndNeverSkipped(string $target): void
    {
        self::assertSame([[1, 'WRONG_EVENT'], true, 0, 0, 'running', ['6', '7', '8']], self::inApp($target, <<<'PHP'
        prepare();
        started();
        for ($n = 1; $n <= 8; $n++) {
            append('/row/' . $n);
        }
        $id = 'titles_1';
        stored()->save([$id => ['position' => 5]]);
        stored()->write($id, ['state' => 'halted', 'event_id' => '5', 'event_type' => 'read-after', 'error' => 'refused', 'attempts' => 3, 'failures' => ['read:5' => 3]]);
        $halted = status($id);
        $skip = ops('skip', $id, '5');
        $same = status($id) === $halted;
        $pid = subscribe(static fn (StoredEvent $e) => note($e->id), ['id' => $id]);
        usleep(500_000);
        $before = count(noted());
        $retry = ops('retry', $id);
        until(static fn (): bool => stored()->load($id) === 8);
        $state = status($id)['state'];
        stop($pid);
        $handled = noted();
        sort($handled);
        return [[$skip['code'], $skip['answer']['error'] ?? $skip['answer']['code'] ?? $skip['output']], $same, $before, $retry['code'], $state, $handled];
        PHP));
    }

    // blueprint-test: R7-8.undeclared-subscription-is-not-listed
    #[DataProvider('targets')]
    public function testAHaltedSubscriptionTheAppNoLongerDeclaresIsNotListed(string $target): void
    {
        self::assertSame([false, [], 'OK', 0, true, true], self::inApp($target, <<<'PHP'
        boot();
        started();
        $ids = Kit\declared();
        stored()->ensure(['old_rows_1' => 'beginning'], static fn (): ?int => null);
        stored()->write('old_rows_1', ['state' => 'halted', 'event_id' => '1', 'event_type' => 't', 'error' => 'x', 'attempts' => 3]);
        $health = get('/health')['body'];
        database()->selectCollection('subscriptions')->deleteOne(['_id' => $ids[0]]);
        $listed = get('/health/subscriptions')['body']['subscriptions'];
        $status = ops('status');
        $fine = static function (array $entries) use ($ids): bool {
            $found = array_column($entries, 'id');
            sort($found);
            sort($ids);
            return count($ids) > 5 && $found === $ids && array_unique(array_column($entries, 'state')) === ['running'];
        };
        return [
            str_contains(json_encode([$health, $listed, $status['answer']]), 'old_rows_1'), $health['haltedSubscriptions'], $health['status']['subscriptions'],
            $status['code'], $fine($listed), $fine($status['answer']['subscriptions']),
        ];
        PHP));
    }

    // blueprint-test: R8-16.more-work-than-connections-ends
    #[DataProvider('targets')]
    public function testMoreCommandsAndStepsThanConnectionsAllEnd(string $target): void
    {
        $small = [];
        foreach ($target === App::POSTGRES ? ['StoreServer' => 'CONNECTIONS = 10', 'EventStore' => 'FEED_CONNECTIONS = 3'] : [] as $class => $size) {
            $path = 'src/Shared/EventStore/' . $class . '.php';
            $small[$path] = (string) preg_replace('/' . $size . ';/', strstr($size, '=', true) . '= 1;', App::files('library', $target)[$path], 1, $count);
            self::assertSame(1, $count);
        }
        [$accepted, $instances, $ms, $counted, $troubled] = self::inApp($target, <<<'PHP'
        boot();
        started();
        $app = Kit\kernel()->getProjectDir();
        if (Kit\onPostgres()) {
            env('EVENTSTORE_SERVER', Kit\notes() . '.sock');
            $server = proc_open(['php', 'bin/console', 'app:event-store-server', '--no-debug'], [1 => ['file', Kit\notes() . '.server', 'w'], 2 => ['redirect', 1]], $pipes, $app);
            until(static fn (): bool => file_exists(getenv('EVENTSTORE_SERVER')));
        }
        $worker = proc_open(['php', 'bin/console', 'app:worker', '--no-debug'], [1 => ['file', Kit\notes() . '.worker', 'w'], 2 => ['redirect', 1]], $pipes, $app);
        until(static fn (): bool => is_file(getenv('OPS_HEARTBEAT')));
        $times = ['dueAt' => '2099-01-01T00:00:00.000Z', 'remindAt' => '2098-01-01T00:00:00.000Z'];
        $all = range(0, 31);
        $from = 0.0;
        $opened = together(array_map(static fn (int $n): Closure => static function () use ($n, $times): array {
            $open = post('/circulation/open-loan', ['copyId' => 'c' . $n, 'readerId' => 'r' . $n, 'email' => 'a@b.example', 'title' => 'T'] + $times);
            $renew = post('/circulation/renew-loan', ['id' => $open['body']['id'] ?? ''] + $times);
            return [$open['status'], $renew['status'], $renew['body']];
        }, $all), static fn () => get('/health'), static function () use (&$from): void { $from = microtime(true); });
        $rows = database()->selectCollection('pm_loan_watch');
        until(static fn (): bool => $rows->countDocuments() === 32, 60_000);
        $ms = (microtime(true) - $from) * 1000;
        $seen = [
            count(array_filter($opened, static fn (mixed $o): bool => is_array($o) && $o[0] < 300 && $o[1] < 300)) === 32 ? 32 : $opened, $rows->countDocuments(), $ms,
            $rows->countDocuments(['$or' => [['failures' => ['$gt' => 0]], ['stepFailures' => ['$gt' => 0]]]]),
            database()->selectCollection('subscriptions')->countDocuments(['$or' => [['failures' => ['$exists' => true, '$ne' => []]], ['state' => 'halted']]]),
        ];
        foreach (array_filter([$worker, $server ?? null]) as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        return $seen;
        PHP, files: $small);
        self::assertSame([32, 32, 0, 0], [$accepted, $instances, $counted, $troubled]);
        self::assertLessThan(60_000, $ms);
    }

    private static function overTls(string $target, bool $trusted, string $body): mixed
    {
        $got = null;
        self::withApp($target, static function (App $app) use ($trusted, $body, &$got): void {
            $new = static fn (): \OpenSSLAsymmetricKey => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $config = $app->dir . '/tls.cnf';
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\n[leaf]\nsubjectAltName=IP:127.0.0.1,DNS:localhost\nextendedKeyUsage=serverAuth\n");
            $sign = static fn (string $name, \OpenSSLAsymmetricKey $key, mixed $by, \OpenSSLAsymmetricKey $byKey, string $kind): \OpenSSLCertificate => openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key, ['config' => $config]), $by, $byKey, 1, ['config' => $config, 'x509_extensions' => $kind, 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
            [$caKey, $key] = [$new(), $new()];
            $ca = $sign('it', $caKey, null, $caKey, 'ca');
            openssl_x509_export_to_file($ca, $app->dir . '/ca.pem');
            openssl_x509_export($sign('127.0.0.1', $key, $ca, $caKey, 'leaf'), $cert);
            openssl_pkey_export($key, $private);
            file_put_contents($app->dir . '/server.pem', $cert . $private);
            @mkdir($app->dir . '/ini');
            file_put_contents($app->dir . '/ini/ca.ini', $trusted ? 'curl.cainfo=' . $app->dir . "/ca.pem\n" : '');
            $got = $app->ask(self::KIT . self::HELPERS . $body . ' return [$got, in_array("secured", noted(), true)];', $app->dir . '/server.pem', ['PHP_INI_SCAN_DIR' => ':' . $app->dir . '/ini', 'PGSSLROOTCERT' => $app->dir . '/ca.pem']);
        });

        return $got;
    }
}
