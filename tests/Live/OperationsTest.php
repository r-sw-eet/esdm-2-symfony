<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Running an app in production: its doors, large bodies, stopping, a silent worker, a store that is away. */
final class OperationsTest extends LiveTestCase
{
    private const COURSES = 'courses';
    private const COURSES_LIST = '/enrolment/list-courses';
    private const COURSES_COMMAND = '/enrolment/open-course';
    private const EXTERNAL = '0010-external-systems';
    private const SEARCH = '0009-search-index';
    private const LIST_COMPANY = '/listing/list-company';

    private const MIB = 1_048_576;
    private const TOO_LARGE = ['error' => 'BODY_TOO_LARGE', 'message' => 'The request body has more than 1048576 bytes', 'details' => ['errorCode' => 'BODY_TOO_LARGE']];
    public const EVENT_TOO_LARGE = ['error' => 'BODY_TOO_LARGE', 'message' => 'An event of this command is larger than the event store accepts', 'details' => ['errorCode' => 'BODY_TOO_LARGE']];
    private const UNAVAILABLE = ['error' => 'SERVICE_UNAVAILABLE', 'message' => 'A store gave no answer in time', 'details' => ['errorCode' => 'STORE_UNAVAILABLE']];
    private const NOTHING_HERE = ['error' => 'NOT_FOUND', 'message' => 'There is nothing at this path', 'details' => ['errorCode' => 'NOT_FOUND']];

    private const READY = self::KIT . "boot();\nstarted();\n";

    // blueprint-test: R9-7.console-routes-need-the-switch
    #[DataProvider('targets')]
    public function testTheConsoleNeedsTheSwitchWithExactlyTrue(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        foreach ([null, '', '1', 'TRUE', 'true ', 'true'] as $value) {
            if ($value !== null) {
                env('DEV_CONSOLE', $value);
            }
            $answers = array_map(static fn (string $path): array => get($path, ['origin' => 'http://console.test']), ['/_dev/catalog', '/_dev/bpmn', '/_dev/events', $input]);
            $all[] = [array_column($answers, 'status'), array_map(static fn (array $a): ?string => $a['headers']['access-control-allow-origin'][0] ?? null, $answers)];
            $all[] = [Kit\call('OPTIONS', $input)['status']];
        }
        return $all;
        PHP, self::COURSES_LIST, self::COURSES);
        $off = [[[404, 404, 404, 200], [null, null, null, null]], [404]];
        self::assertSame([...$off, ...$off, ...$off, ...$off, ...$off, [[200, 200, 200, 200], ['*', '*', '*', '*']], [204]], $got);
    }

    // blueprint-test: R9-8.ready-once-the-worker-has-started
    #[DataProvider('targets')]
    public function testTheApiIsReadyOnceTheWorkerHasStarted(string $target): void
    {
        $starting = [503, 'STARTING', '1'];
        self::assertSame([$starting, $starting, [200, ['ready' => true]], [200, ['ready' => true]]], self::inApp($target, <<<'PHP'
        store()->setup();
        $ready = static function (): array {
            $answer = get('/health/ready');
            return $answer['status'] === 200 ? [200, $answer['body']] : [$answer['status'], $answer['body']['details']['errorCode'] ?? null, $answer['headers']['retry-after'][0] ?? null];
        };
        $all = [$ready()];
        boot();
        $all[] = $ready();
        started();
        $all[] = $ready();
        env('DEV_CONSOLE', 'true');
        $all[] = $ready();
        return $all;
        PHP, example: self::COURSES));
    }

    // blueprint-test: R10-16.unknown-path-has-the-envelope
    #[DataProvider('targets')]
    public function testAPathTheAppDoesNotHaveAnswersTheEnvelope(string $target): void
    {
        $paths = [['GET', '/'], ['GET', '/no/such-path'], ['GET', '/_dev/catalog'], ['GET', '/_dev/events'], ['GET', self::COURSES_COMMAND], ['POST', '/enrolment/no-such-command', []], ['GET', self::COURSES_LIST . '/'], ['DELETE', self::COURSES_LIST]];
        self::assertSame(array_fill(0, count($paths), [404, 'application/json', self::NOTHING_HERE, false]), self::inApp($target, <<<'PHP'
        boot();
        started();
        return array_map(static function (array $c): array {
            $answer = Kit\call(...$c);
            return [$answer['status'], $answer['headers']['content-type'][0] ?? null, $answer['body'], isset($answer['headers']['allow'])];
        }, $input);
        PHP, $paths, self::COURSES));
    }

    // blueprint-test: R10-23.parameter-name-is-plain-text
    #[DataProvider('targets')]
    public function testTheNameOfAParameterIsPlainText(string $target): void
    {
        $names = ['__proto__', 'constructor', 'branch[]', 'branch[$ne]', 'branch.x', '$where', '', '0'];
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        $sent = static function (string $query): array {
            ['status' => $status, 'body' => $body] = get('/listing/find-companies?' . $query);
            return [$status, $body['details']['errorCode'] ?? null, $body['details']['parameter'] ?? null];
        };
        return [...array_map(static fn (string $name): array => $sent(rawurlencode($name) . '=x'), $input), $sent('branch[]=x'), $sent('%ff=x')[0]];
        PHP, $names, '0008-query-parameters');
        self::assertSame(400, array_pop($got));
        self::assertSame(array_map(static fn (string $name): array => [400, 'UNKNOWN_PARAMETER', $name], [...$names, 'branch[]']), $got);
    }

    // blueprint-test: R11-20.body-above-the-limit-is-413
    #[DataProvider('targets')]
    public function testABodyOfOneMebibyteIsTakenAndOneByteMoreIsNot(string $target): void
    {
        self::withServer($target, self::EXTERNAL, [], static function (App $app, string $url): void {
            $body = static fn (string $id, int $size): string => str_pad((string) json_encode(['id' => $id, 'name' => 'Firma', 'email' => 'a@example.org']), $size);
            self::assertSame(200, self::send($url . self::LIST_COMPANY, $body('a', self::MIB))[0]);
            self::assertSame(200, self::send($url . self::LIST_COMPANY, $body('b', self::MIB), true)[0]);
            foreach ([['c', self::MIB + 1, false], ['d', self::MIB + 1, true], ['e', 17 * self::MIB, false], ['g', 17 * self::MIB, true]] as [$id, $size, $chunked]) {
                self::assertSame([413, self::TOO_LARGE], self::send($url . self::LIST_COMPANY, $body($id, $size), $chunked), $id);
            }
            // a form is a body like any other, and the signature is not looked at
            self::assertSame([413, self::TOO_LARGE], self::send($url . self::LIST_COMPANY, $body('f', 17 * self::MIB), false, 'application/x-www-form-urlencoded'));
            self::assertSame([413, self::TOO_LARGE], self::send($url . '/hooks/psp/payment-settled', $body('h', self::MIB + 1)));
            self::assertSame('OK', json_decode((string) file_get_contents($url . '/health'), true)['status']['httpApi']);
            self::assertSame(['a', 'b'], self::storedIds($app));
        });
    }

    // blueprint-test: R11-36.body-that-is-no-utf-8-is-400
    #[DataProvider('targets')]
    public function testABodyThatIsNoUtf8IsRefused(string $target): void
    {
        self::assertSame([array_fill(0, 5, [400, 'INVALID_BODY']), 200, ['ä']], self::inApp($target, <<<'PHP'
        boot();
        started();
        $send = static fn (string $name): array => post('/listing/list-company', '{"id":"a","name":"' . $name . '","email":"a@example.org"}');
        $bad = array_map(static function (string $name) use ($send): array {
            $answer = $send($name);
            return [$answer['status'], $answer['body']['details']['errorCode'] ?? null];
        }, ["\xff", "\xc3", "\xc0\xaf", "\xed\xa0\x80", "\xf4\x90\x80\x80"]);
        return [$bad, $send("\xc3\xa4")['status'], array_map(static fn (StoredEvent $e): string => $e->payload['name'], events())];
        PHP, example: self::EXTERNAL));
    }

    // blueprint-test: R11-36.marked-or-encoded-body-is-400
    #[DataProvider('targets')]
    public function testABodyWithAByteOrderMarkOrInAnEncodingIsRefused(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        env('PSP_WEBHOOK_SECRET', 'geheim');
        boot();
        started();
        $company = json_encode(['id' => 'c9', 'name' => 'Firma', 'email' => 'a@example.org']);
        $payment = json_encode(['paymentId' => 'p9', 'amount' => 5]);
        $sent = static function (string $path, string $body, ?string $encoding = null): string {
            $answer = post($path, $body, ['x-signature' => hash_hmac('sha256', $body, 'geheim')] + ($encoding === null ? [] : ['content-encoding' => $encoding]));

            return $answer['status'] . ' ' . ($answer['body']['details']['errorCode'] ?? '');
        };
        [$command, $hook] = ['/listing/list-company', '/hooks/psp/payment-settled'];
        $refused = [
            $sent($command, "\xEF\xBB\xBF" . $company),
            $sent($command, gzencode($company), 'gzip'),
            $sent($command, $company, 'gzip'),
            $sent($command, gzencode(str_repeat(' ', 50 * 1_048_576)), 'gzip'),
            $sent($command, $company, 'identity, gzip'),
            $sent($hook, "\xEF\xBB\xBF" . $payment),
            $sent($hook, gzencode($payment), 'gzip'),
        ];
        return [array_values(array_unique($refused)), $sent($command, $company, 'Identity'), count(events())];
        PHP, example: self::EXTERNAL);
        self::assertSame([['400 INVALID_BODY'], '200 ', 1], $got);
    }

    // blueprint-test: R11-20.event-above-the-limit-of-the-store-is-413
    public function testAnEventThatIsTooLargeForTheStoreIs413(): void
    {
        $got = self::inApp(App::ESDB, <<<'PHP'
        boot();
        started();
        $list = static fn (string $name): array => post('/listing/list-company', ['id' => 'c1', 'name' => $name, 'email' => 'a@example.org']);
        $large = $list(str_repeat('x', 100_000));
        unset($large['headers']);
        return [$large, count(events()), $list('x')['status']];
        PHP, example: self::EXTERNAL);
        self::assertSame([['status' => 413, 'body' => self::EVENT_TOO_LARGE], 0, 200], $got);
    }

    // blueprint-test: R11-22.stored-commands-are-answered-on-a-stop
    #[DataProvider('targets')]
    public function testAStopAnswersTheCommandsThatAreStored(string $target): void
    {
        $slow = static function (array $files): array {
            $path = 'src/Shared/EventStore/EventStore.php';
            $text = (string) preg_replace('/public function append\(/', 'public function appendNow(', $files[$path], -1, $count);
            self::assertSame(1, $count);
            preg_match('/public function appendNow\((.*?)\): void/s', $text, $signature) ?: self::fail('append has another shape');

            return [$path => (string) preg_replace('/\}\s*$/D', <<<PHP

                public function append({$signature[1]}): void
                {
                    \$this->appendNow(...func_get_args());
                    usleep(500_000);
                }
            }
            PHP, $text)];
        };
        self::withServer($target, self::EXTERNAL, $slow(App::files(self::EXTERNAL, $target)), static function (App $app, string $url, Background $api): void {
            $multi = curl_multi_init();
            $open = $answered = [];
            $next = array_fill(0, 40, 0);
            $create = static function (int $client) use ($multi, $url, &$open, &$next): void {
                $id = 'c' . $client . '-' . $next[$client]++;
                $handle = curl_init($url . self::LIST_COMPANY);
                curl_setopt_array($handle, [CURLOPT_POSTFIELDS => json_encode(['id' => $id, 'name' => 'Firma', 'email' => 'a@example.org']), CURLOPT_HTTPHEADER => ['content-type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
                curl_multi_add_handle($multi, $handle);
                $open[spl_object_id($handle)] = [$handle, $client, $id];
            };
            array_map($create, array_keys($next));
            $told = false;
            $end = microtime(true) + 90;
            while ($open !== [] && microtime(true) < $end) {
                curl_multi_exec($multi, $running);
                while (($done = curl_multi_info_read($multi)) !== false) {
                    [$handle, $client, $id] = $open[spl_object_id($done['handle'])];
                    unset($open[spl_object_id($handle)]);
                    if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200) {
                        $answered[] = $id;
                    }
                    curl_multi_remove_handle($multi, $handle);
                    if ($api->running()) {
                        $create($client);
                    }
                }
                if (!$told && count($answered) >= 60) {
                    $told = true;
                    $api->signal(SIGTERM);
                }
                curl_multi_select($multi, 0.01);
            }
            self::assertTrue($told, $api->log());
            self::assertSame(0, $api->wait(20), $api->log());
            self::assertSame([], array_values(array_diff(self::storedIds($app), $answered)));
        }, ['APP_CPUS' => '2']);
    }

    // blueprint-test: R11-22.stop-ends-at-its-deadline
    #[DataProvider('targets')]
    public function testARequestThatNeverEndsDoesNotHoldUpTheStop(string $target): void
    {
        self::withServer($target, self::EXTERNAL, [], static function (App $app, string $url, Background $api): void {
            $slow = stream_socket_client(str_replace('http', 'tcp', $url));
            fwrite($slow, "POST /listing/list-company HTTP/1.1\r\nhost: x\r\ncontent-type: application/json\r\ncontent-length: 50\r\n\r\n{");
            usleep(300_000);
            $from = microtime(true);
            $api->signal(SIGTERM);
            $code = $api->wait(30);
            $took = microtime(true) - $from;
            self::assertSame(0, $code, $api->log());
            self::assertGreaterThan(7.5, $took, $api->log());
            self::assertLessThan(15, $took);
        }, ['APP_CPUS' => '2']);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function largePages(): array
    {
        return ['symfony-postgres, 20 MiB' => [App::POSTGRES, 5], 'symfony-esdb, 20 MiB' => [App::ESDB, 5]];
    }

    // blueprint-test: R11-25.page-of-large-rows-answers
    #[DataProvider('largePages')]
    public function testAPageOfLargeRowsAnswers(string $target, int $count): void
    {
        $got = self::inApp($target, <<<'PHP'
        // the limit of the image
        ini_set('memory_limit', '512M');
        boot();
        started();
        $size = 4 * 1048576;
        for ($n = 0; $n < $input; $n++) {
            rows('rm_companies')->insertOne(['id' => sprintf('c%03d', $n), 'name' => 'Firma', 'city' => 'Hamm', 'description' => str_repeat('x', $size), '_position' => $n, '_sort' => ['name' => 'firma']]);
        }
        return array_map(static function (string $query) use ($size): array {
            ['status' => $status, 'body' => $body] = get('/listing/find-companies?' . $query);
            return [$status, $body['total'] ?? $body, array_map(static fn (array $row): int => (int) substr($row['id'], 1), $body['items'] ?? []),
                array_filter($body['items'] ?? [], static fn (array $row): bool => strlen($row['description']) !== $size || isset($row['_id']) || isset($row['_position'])) === []];
        }, ['pageSize=50', 'pageSize=50&near=51,7&sort=distance', 'pageSize=2&page=2']);
        PHP, $count, self::SEARCH);
        $all = [200, $count, range(0, $count - 1), true];
        self::assertSame([$all, $all, [200, $count, [2, 3], true]], $got);
    }

    /** The store holds 100 MB of a page at once, so this one is read in another way. */
    // blueprint-test: R11-25.page-of-large-rows-answers
    #[DataProvider('targets')]
    #[Group('full')]
    public function testAPageOfMoreThan100MbAnswers(string $target): void
    {
        $this->testAPageOfLargeRowsAnswers($target, 28);
    }

    // blueprint-test: R11-26.vocabulary-above-16-mb-starts
    #[DataProvider('targets')]
    public function testAnAppWithMoreWordsThanOneDocumentHoldsStarts(string $target): void
    {
        self::assertSame([20_000, 20_000], self::inApp($target, <<<'PHP'
        // the limit of the image
        ini_set('memory_limit', '512M');
        boot();
        // 200 rows with 100 words of 1 000 letters each: 20 MB
        for ($r = 0; $r < 200; $r++) {
            $words = array_map(static fn (int $w): string => strtr(sprintf('%06d', $r * 100 + $w), '0123456789', 'bcdfghjklm') . str_repeat('x', 994), range(0, 99));
            rows('rm_companies')->insertOne(['id' => 'c' . $r, 'name' => '', 'description' => implode(' ', $words), '_position' => $r, '_words' => ['description' => $words], '_second' => [], '_sort' => []]);
        }
        rows('derived_fields')->deleteMany([]);
        $vocabulary = rows('rm_companies_vocabulary');
        $words = ['_id' => ['$type' => 'string']];
        boot();
        $counts = [$vocabulary->countDocuments($words)];
        $vocabulary->deleteMany($words);
        boot();
        return [...$counts, $vocabulary->countDocuments($words)];
        PHP, example: self::SEARCH));
    }

    // blueprint-test: R11-27.third-failure-at-boot-ends-the-process
    #[DataProvider('targets')]
    public function testAStepThatTheStoreRefusesEndsTheBootAtTheThirdTry(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::KIT . "database()->createCollection('derived_fields', ['validator' => ['never' => 1]]);");
            $worker = $app->worker();
            $code = $worker->wait(60);
            $worker->stop(SIGKILL);
            $log = $worker->log();
            self::assertSame(1, $code, $log);
            self::assertSame(2, substr_count($log, 'Waiting for readStore rows'), $log);
            self::assertStringContainsString('boot failed: readStore rows: ', $log);
            self::assertStringContainsString('Document failed validation', $log);
        }, self::SEARCH);
    }

    // blueprint-test: R11-28.silent-worker-is-degraded
    #[DataProvider('targets')]
    public function testHealthNamesAWorkerThatWasNotHeardOfFor60Seconds(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        $beats = rows('heartbeats');
        $shown = static function (?int $age) use ($beats): array {
            $at = null;
            if ($age !== null) {
                $at = new MongoDB\BSON\UTCDateTime((int) (microtime(true) * 1000) - $age);
                $beats->updateOne(['_id' => 'worker'], ['$set' => ['at' => $at]], ['upsert' => true]);
                $at = $at->toDateTime()->format('Y-m-d\TH:i:s.v\Z');
            }
            ['status' => $status, 'body' => $body] = get('/health');
            return [$status, $body['status']['worker'] ?? null, $body['status']['subscriptions'], array_map(static fn (array $d): array => ['since' => $d['since'] === $at] + $d, $body['degraded'])];
        };
        $all = [$shown(null), $shown(50_000), $shown(70_000)];
        $status = ops('status');
        $beats->deleteMany([]);
        // without a beat the start of the asked process counts
        env('APP_STARTED_AT', (string) (time() - 70));
        $silent = get('/health')['body'];
        return [$all, [$status['code'], $status['answer']['status']['worker'] ?? null, array_column($status['answer']['degraded'], 'id')], [$silent['status']['worker'], array_column($silent['degraded'], 'id')]];
        PHP, example: self::SEARCH);
        self::assertSame([
            [[200, 'OK', 'OK', []], [200, 'OK', 'OK', []], [200, 'DEGRADED', 'OK', [['since' => true, 'id' => 'worker', 'error' => 'no heartbeat for 60 s']]]],
            [1, 'DEGRADED', ['worker']],
            ['DEGRADED', ['worker']],
        ], $got);
    }

    // blueprint-test: R11-28.worker-beats-in-the-read-store
    #[DataProvider('targets')]
    public function testTheWorkerWritesItsHeartbeatEvery10Seconds(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $worker = $app->worker();
            try {
                $apart = $app->ask(self::KIT . <<<'PHP'
                $at = static fn (): ?int => ($beat = rows('heartbeats')->findOne(['_id' => 'worker'])) === null ? null : (int) (string) $beat['at'];
                $first = until($at, 60_000);
                return until(static fn (): int|false => ($now = $at()) > $first ? $now - $first : false, 60_000);
                PHP);
            } finally {
                $worker->stop();
            }
            self::assertGreaterThan(8_000, $apart);
            self::assertLessThan(30_000, $apart);
        }, self::SEARCH);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function standing(): array
    {
        $all = [];
        foreach (App::TARGETS as $target) {
            $all[$target . ', the runner'] = [$target, 'src/Shared/Subscription/Runner.php', '$this->askFeed($pool);', 'microtime(true) - $_SERVER["REQUEST_TIME_FLOAT"] > 3'];
            $all[$target . ', the supervisor'] = [$target, 'src/Shared/Ops/Supervisor.php', 'usleep(self::TURN_MS * 1000);', 'microtime(true) - $_SERVER["REQUEST_TIME_FLOAT"] > 3'];
        }

        return $all;
    }

    // blueprint-test: R11-29.worker-that-stands-still-ends-itself
    #[DataProvider('standing')]
    #[Group('full')]
    public function testAWorkerWhoseLoopStandsStillEndsItself(string $target, string $path, string $in, string $when): void
    {
        $text = App::files(self::SEARCH, $target)[$path];
        self::assertSame(1, substr_count($text, $in));
        $stands = str_replace($in, $in . ' if (' . $when . ') { fwrite(STDERR, "it stands\n"); while (true); }', $text);
        self::withApp($target, static function (App $app): void {
            $worker = $app->worker();
            self::waitFor(static fn (): bool => str_contains($worker->log(), 'it stands'), $worker->log(...), 60);
            $from = microtime(true);
            $code = $worker->wait(120);
            $took = microtime(true) - $from;
            $worker->stop(SIGKILL);
            self::assertContains($code, [1, 137], $worker->log());
            self::assertGreaterThan(25, $took);
            self::assertLessThan(90, $took);
            self::assertStringContainsString('stands still for 30 s', $worker->log());
        }, self::SEARCH, files: [$path => $stands]);
    }

    /** A machine that slept, or a debugger, is no reason to end. */
    // blueprint-test: R11-29.worker-that-stands-still-ends-itself
    #[DataProvider('targets')]
    #[Group('full')]
    public function testAWorkerThatWasPausedGoesOn(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $worker = $app->worker();
            self::waitFor(static fn (): bool => is_file($app->env['OPS_HEARTBEAT']), $worker->log(...));
            sleep(2);
            $worker->signal(SIGSTOP, true);
            sleep(40);
            $worker->signal(SIGCONT, true);
            sleep(8);
            self::assertTrue($worker->running(), $worker->log());
            self::assertSame(0, $worker->stop(), $worker->log());
        }, self::SEARCH);
    }

    // blueprint-test: R11-23.empty-password-ends-the-app
    public function testAnAppOnPostgresRefusesAnEmptyPassword(): void
    {
        self::withApp(App::POSTGRES, static function (App $app): void {
            $store = stream_socket_server('tcp://127.0.0.1:0');
            foreach (['api', 'worker'] as $role) {
                $run = $app->api(App::freePort(), ['APP_ROLE' => $role, 'DATABASE_URL' => 'postgresql://app:@' . stream_socket_get_name($store, false) . '/app']);
                $code = $run->wait(60);
                $run->stop(SIGKILL);
                self::assertSame(78, $code, $role . ': ' . $run->log());
                self::assertStringContainsString('eventStore: DATABASE_URL has an empty password', $run->log());
                self::assertFalse(@stream_socket_accept($store, 0), $role . ' opened a connection');
            }
        }, self::SEARCH);
    }

    // blueprint-test: R11-28.worker-beats-during-the-upgrade
    #[DataProvider('targets')]
    public function testTheWorkerBeatsWhileItUpgradesItsRows(string $target): void
    {
        $path = 'src/Shared/Rows/ReadTable.php';
        $held = preg_replace('/(public function upgrade\([^)]*\): void\s*\{)/', "$1\n        while (!is_file(dirname((string) getenv('OPS_HEARTBEAT')) . '/go')) {\n            usleep(50_000);\n        }", App::files(self::SEARCH, $target)[$path], -1, $count);
        self::assertSame(1, $count);
        self::withApp($target, static function (App $app): void {
            $worker = $app->worker();
            $read = static fn (): array => $app->ask(self::KIT . "return [(string) (rows('heartbeats')->findOne(['_id' => 'worker'])['at'] ?? ''), array_column(iterator_to_array(rows('subscriptions')->find([])), 'state')];");
            $seen = [];
            self::waitFor(static function () use ($read, &$seen): bool {
                usleep(500_000);
                $seen[$read()[0]] = true;

                return count(array_diff(array_keys($seen), [''])) >= 3;
            }, $worker->log(...), 60);
            self::assertSame(0, $app->ops('status', '--alive')['code']);
            self::assertStringNotContainsString('Rebuilt', $worker->log());
            self::assertFalse(array_filter($worker->processes(), static fn (string $line): bool => str_contains($line, 'app:observe')) !== [], 'a lane runs before the upgrade is done');
            touch(dirname($app->env['OPS_HEARTBEAT']) . '/go');
            self::waitFor(static fn (): bool => array_filter($worker->processes(), static fn (string $line): bool => str_contains($line, 'app:observe')) !== [] && array_unique($read()[1]) === ['running'], $worker->log(...), 60);
            $worker->stop();
        }, self::SEARCH, files: [$path => $held]);
    }

    // blueprint-test: R11-27.outage-at-any-step-is-waited-out
    #[DataProvider('targets')]
    public function testAnOutageWhileTheStartPositionsAreStoredIsWaitedOut(string $target): void
    {
        $path = 'src/Shared/Subscription/MongoSubscriptions.php';
        $text = preg_replace('/(private function collection\(\): [^{]*\{)/', <<<'PHP'
        $1
                if (str_contains(implode(' ', $_SERVER['argv'] ?? []), 'app:worker')) {
                    $at = dirname((string) getenv('OPS_HEARTBEAT')) . '/outages';
                    file_put_contents($at, 'x', FILE_APPEND);
                    clearstatcache();
                    if (filesize($at) <= 3) {
                        throw new \MongoDB\Driver\Exception\ConnectionTimeoutException('planted outage');
                    }
                }
        PHP, App::files('library', $target)[$path], -1, $count);
        self::assertSame(1, $count);
        self::withApp($target, static function (App $app): void {
            $worker = $app->worker();
            self::waitFor(static function () use ($app): bool {
                usleep(500_000);
                $states = $app->ask(self::KIT . "boot(); return [array_column(iterator_to_array(rows('subscriptions')->find([])), 'state', '_id'), array_keys(wired())];");

                return $states[0] !== [] && array_unique(array_values($states[0])) === ['running'] && array_diff($states[1], array_keys($states[0])) === [];
            }, $worker->log(...), 60);
            self::assertTrue($worker->running(), $worker->log());
            self::assertSame(3, substr_count($worker->log(), 'Waiting for readStore positions'), $worker->log());
            $worker->stop();
        }, files: [$path => $text]);
    }

    // blueprint-test: R11-5.blocked-table-stays-within-the-bound
    public function testABlockedTableCostsNoMoreConnectionsThanTheBound(): void
    {
        self::withServer(App::POSTGRES, 'todo', [], static function (App $app, string $url, Background $api): void {
            $own = static function () use ($app): \PDO {
                $at = parse_url($app->env['DATABASE_URL']);
                $pdo = new \PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $at['host'], $at['port'], ltrim($at['path'], '/')), $at['user'], $at['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                $pdo->exec("SET application_name = 'the test'");

                return $pdo;
            };
            [$holder, $watch] = [$own(), $own()];
            $sessions = static fn (string $and = ''): int => (int) $watch->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND backend_type = 'client backend' AND application_name <> 'the test'" . $and)->fetchColumn();
            $multi = curl_multi_init();
            $open = [];
            $call = static function (int $caller) use ($multi, $url, &$open): void {
                $id = bin2hex(random_bytes(8));
                $handle = curl_init($url . ($caller < 40 ? '/tasks/add-task' : '/tasks/rename-task'));
                curl_setopt_array($handle, [CURLOPT_POSTFIELDS => json_encode(['id' => $id, 'title' => 'T']), CURLOPT_HTTPHEADER => ['content-type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
                curl_multi_add_handle($multi, $handle);
                $open[spl_object_id($handle)] = [$handle, $caller];
            };
            $holder->exec('BEGIN; LOCK TABLE eventstore IN ACCESS EXCLUSIVE MODE');
            $from = microtime(true);
            array_map($call, range(0, 59));
            $most = 0;
            $answers = [];
            $freed = $again = $looked = null;
            while ($open !== [] && microtime(true) - $from < 200) {
                $at = microtime(true) - $from;
                if ($freed === null && $at >= 45) {
                    $holder->exec('ROLLBACK');
                    $freed = $at;
                }
                if ($at - ($looked ?? -1) >= 0.5) {
                    $looked = $at;
                    $most = max($most, $sessions());
                }
                curl_multi_exec($multi, $running);
                while (($done = curl_multi_info_read($multi)) !== false) {
                    [$handle, $caller] = $open[spl_object_id($done['handle'])];
                    unset($open[spl_object_id($handle)]);
                    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                    $code = json_decode((string) curl_multi_getcontent($handle), true)['details']['errorCode'] ?? '';
                    $answers[trim($status . ' ' . $code)] = true;
                    if ($freed !== null && $status === 200 && $caller < 40) {
                        $again ??= $at - $freed;
                    }
                    curl_multi_remove_handle($multi, $handle);
                    if ($freed === null || $at < $freed + 5 || $again === null) {
                        $call($caller);
                    }
                }
                curl_multi_select($multi, 0.05);
            }
            self::assertLessThanOrEqual(11, $most);
            self::assertGreaterThan(5, $most);
            self::assertSame([], array_diff(array_keys($answers), ['200', '409 ILLEGAL_TRANSITION', '503 STORE_UNAVAILABLE']), $api->log());
            self::assertNotNull($again);
            self::assertLessThan(60, $again);
            sleep(30);
            self::assertLessThanOrEqual(10, $sessions());
            self::assertSame(0, $sessions(" AND wait_event_type = 'Lock'"));
        }, ['APP_CPUS' => '2']);
    }

    // blueprint-test: R11-30.part-that-cannot-serve-ends-the-process
    #[DataProvider('targets')]
    public function testAnApiThatCannotListenEndsWithExit1(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::READY);
            $taken = stream_socket_server('tcp://0.0.0.0:0');
            $port = substr((string) strrchr((string) stream_socket_get_name($taken, false), ':'), 1);
            foreach (['1', '2'] as $cpus) {
                $api = $app->api((int) $port, ['APP_CPUS' => $cpus]);
                $code = $api->wait(60);
                $api->stop(SIGKILL);
                self::assertSame(1, $code, $cpus . ': ' . $api->log());
                self::assertStringContainsString('address already in use', $api->log());
            }
        }, self::SEARCH);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function parts(): array
    {
        return [
            'the store server of the api' => [App::POSTGRES, 'api', 'app:event-store-server'],
            'the store server of the worker' => [App::POSTGRES, 'worker', 'app:event-store-server'],
            'the worker beside the api' => [App::ESDB, 'all', 'app:worker'],
            'the api beside the worker' => [App::POSTGRES, 'all', 'frankenphp'],
        ];
    }

    // blueprint-test: R11-30.part-that-cannot-serve-ends-the-process
    #[DataProvider('parts')]
    public function testARoleEndsWithAnyOfItsParts(string $target, string $role, string $part): void
    {
        self::withApp($target, static function (App $app) use ($role, $part): void {
            $app->ask(self::READY);
            $port = App::freePort();
            $run = $app->api($port, ['APP_ROLE' => $role]);
            self::waitFor(static fn (): bool => $role === 'worker' ? is_file($app->env['OPS_HEARTBEAT']) : self::isReady($port), $run->log(...), 60);
            $pids = array_keys(array_filter($run->processes(), static fn (string $line): bool => str_contains($line, $part)));
            self::assertCount(1, $pids);
            posix_kill($pids[0], SIGKILL);
            self::assertSame(1, $run->wait(30), $run->log());
            self::assertStringContainsString('ended with code 137', $run->log());
            // the lanes of a killed supervisor end with the container, which the test does not have
            self::assertSame([], array_filter($run->processes(), static fn (string $line): bool => $part !== 'app:worker' || !preg_match('/app:(observe|process-managers)/', $line)));
            $run->stop(SIGKILL);
        }, self::SEARCH);
    }

    // blueprint-test: R11-31.lost-read-store-answers-503-in-5-s
    // blueprint-test: R11-33.answers-name-no-host
    #[DataProvider('targets')]
    public function testWithoutItsReadStoreAQueryAnswers503AndNothingAboutTheStore(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        $proxy = new Proxy(getenv('MONGO_URL'));
        env('MONGO_URL', $proxy->url);
        boot();
        started();
        $log = Kit\notes() . '.errors';
        ini_set('error_log', $log);
        $timed = static function (string $path): array {
            $from = microtime(true);
            $answer = get($path);
            return [$answer['status'], $answer['body'], microtime(true) - $from];
        };
        $before = $timed('/listing/find-companies')[0];
        $proxy->sever();
        $timed('/listing/find-companies');
        $query = $timed('/listing/find-companies');
        $logged = [str_contains((string) @file_get_contents($log), parse_url($proxy->url, PHP_URL_HOST) . ':' . parse_url($proxy->url, PHP_URL_PORT))];
        @unlink($log);
        $subscriptions = $timed('/health/subscriptions');
        $logged[] = str_contains((string) @file_get_contents($log), parse_url($proxy->url, PHP_URL_HOST) . ':' . parse_url($proxy->url, PHP_URL_PORT));
        $health = get('/health');
        return [$before, $query, $subscriptions, [$health['status'], $health['body']['status']['readStore'], $health['body']['status']['worker'] ?? null], $logged];
        PHP, example: self::SEARCH);
        self::assertGreaterThan(4, $got[1][2]);
        self::assertLessThan(20, $got[1][2]);
        self::assertSame([200, [503, self::UNAVAILABLE], [503, self::UNAVAILABLE], [200, 'ERROR', 'ERROR'], [true, true]], [$got[0], array_slice($got[1], 0, 2), array_slice($got[2], 0, 2), $got[3], $got[4]]);
    }

    // blueprint-test: R11-37.correlation-header-counts-when-it-is-plain
    #[DataProvider('targets')]
    public function testACorrelationHeaderCountsWithUpTo200VisibleCharacters(string $target): void
    {
        self::assertSame([str_repeat('c', 200), 'minted', 'second', 'third', 'minted', 'minted'], self::inApp($target, <<<'PHP'
        boot();
        started();
        $sent = static function (array $headers) use (&$n): string {
            $id = 'c' . ++$n;
            $given = post('/listing/list-company', ['id' => $id, 'name' => 'Firma', 'email' => 'a@example.org'], $headers)['headers']['x-correlation-id'][0];
            $event = array_values(array_filter(events(), static fn (StoredEvent $e): bool => $e->payload['id'] === $id))[0];
            return $given !== $event->correlationId ? 'differs' : (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $given) === 1 ? 'minted' : $given);
        };
        return array_map($sent, [
            ['x-correlation-id' => str_repeat('c', 200)],
            ['x-correlation-id' => str_repeat('c', 201)],
            ['x-correlation-id' => '', 'x-request-id' => 'second'],
            ['x-correlation-id' => 'two words', 'request-id' => 'third'],
            ['x-correlation-id' => 'café'],
            [],
        ]);
        PHP, example: self::EXTERNAL));
    }

    /**
     * The api of an app as the image starts it, on a port of its own, once it is ready.
     *
     * @param array<string, string> $files
     * @param \Closure(App, string, Background): void $test
     * @param array<string, string> $env
     */
    private static function withServer(string $target, string $example, array $files, \Closure $test, array $env = []): void
    {
        self::withApp($target, static function (App $app) use ($test, $env): void {
            $app->ask(self::READY);
            $port = App::freePort();
            $api = $app->api($port, $env);
            try {
                self::waitFor(static fn (): bool => self::isReady($port), $api->log(...), 60);
                $test($app, 'http://127.0.0.1:' . $port, $api);
            } finally {
                $api->stop(SIGKILL);
            }
        }, $example, files: $files);
    }

    private static function isReady(int $port): bool
    {
        return @file_get_contents('http://127.0.0.1:' . $port . '/health/ready') !== false;
    }

    /** @return list<string> */
    private static function storedIds(App $app): array
    {
        return $app->ask(self::KIT . '$ids = array_map(static fn (StoredEvent $e): string => $e->payload[\'id\'], events()); sort($ids); return $ids;');
    }

    /** @return array{0: int, 1: mixed} status and body */
    private static function send(string $url, string $body, bool $chunked = false, string $type = 'application/json'): array
    {
        $handle = curl_init($url);
        $at = 0;
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['content-type: ' . $type, 'expect:', ...($chunked ? ['transfer-encoding: chunked'] : [])]] + ($chunked
            ? [CURLOPT_POST => true, CURLOPT_READFUNCTION => static function ($handle, $file, int $length) use ($body, &$at): string {
                $part = substr($body, $at, $length);
                $at += strlen($part);

                return $part;
            }]
            : [CURLOPT_POSTFIELDS => $body]));
        $answer = curl_exec($handle);

        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), is_string($answer) ? json_decode($answer, true) : curl_error($handle)];
    }

    /** @param \Closure(): string $why */
    private static function waitFor(\Closure $check, \Closure $why, int $seconds = 30): void
    {
        for ($end = microtime(true) + $seconds; !$check(); usleep(20_000)) {
            if (microtime(true) > $end) {
                self::fail($why());
            }
        }
    }
}
