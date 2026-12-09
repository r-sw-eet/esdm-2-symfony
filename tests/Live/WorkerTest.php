<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The processes of a generated app: boot, probes, heartbeat, health and the maintenance command. */
final class WorkerTest extends LiveTestCase
{
    private const ALIVE = ['status', '--alive'];

    /** @return array<string, array{0: string, 1: string}> */
    public static function endings(): array
    {
        $all = [];
        foreach (App::TARGETS as $target) {
            $all[$target . ', an error'] = [$target, "throw new \\RuntimeException('dead');"];
            $all[$target . ', a return'] = [$target, 'return 0;'];
        }

        return $all;
    }

    // blueprint-test: S3-app.dead-feed-ends-the-worker
    #[DataProvider('endings')]
    public function testAFeedThatEndsEndsTheWorker(string $target, string $ending): void
    {
        $path = 'src/Shared/Process/ProcessWorkerCommand.php';
        $text = App::files('library', $target)[$path];
        $start = "    protected function execute(InputInterface \$input, OutputInterface \$output): int\n    {\n";
        self::assertStringContainsString($start, $text);
        $dies = str_replace($start, $start . "        sleep(1);\n        \$output->writeln('beat before the end: ' . var_export(is_file((string) getenv('OPS_HEARTBEAT')), true));\n        " . $ending . "\n", $text);
        self::withApp($target, static function (App $app): void {
            $worker = $app->worker();
            self::waitFor(static fn (): bool => !$worker->running(), $worker->log(...));
            $log = $worker->log();
            self::assertStringContainsString('beat before the end: true', $log);
            self::assertStringContainsString('lane process ended', $log);
            self::assertFileDoesNotExist($app->env['OPS_HEARTBEAT']);
            self::assertSame([], array_filter(glob('/proc/[0-9]*/cwd') ?: [], static fn (string $p): bool => @readlink($p) === $app->dir));
            self::assertSame(1, $worker->stop());
        }, files: [$path => $dies]);
    }

    /** The feed is the last process a runner forks, after the 16 that handle events. */
    // blueprint-test: S3-app.dead-feed-ends-the-worker
    #[DataProvider('targets')]
    public function testAKilledFeedProcessEndsTheWorker(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $worker = $app->worker();
            $pool = [];
            self::waitFor(static function () use ($app, &$pool): bool {
                $children = [];
                foreach (glob('/proc/[0-9]*') ?: [] as $dir) {
                    if (@readlink($dir . '/cwd') === $app->dir && preg_match('/^PPid:\s+(\d+)/m', (string) @file_get_contents($dir . '/status'), $parent) === 1) {
                        $children[(int) $parent[1]][] = (int) basename($dir);
                    }
                }
                $pool = array_reduce($children, static fn (array $most, array $of): array => count($of) > count($most) ? $of : $most, []);

                return count($pool) === 17;
            }, $worker->log(...));
            posix_kill(max($pool), SIGKILL);
            self::waitFor(static fn (): bool => !$worker->running(), $worker->log(...));
            self::assertMatchesRegularExpression('/of the pool (ended|closed)/', $worker->log());
            self::assertSame(1, $worker->stop());
        });
    }

    // blueprint-test: R7-10.command-before-start-positions-is-refused
    #[DataProvider('targets')]
    public function testACommandBeforeTheSubscriptionsHaveTheirStartIsRefused(string $target): void
    {
        self::assertSame([[503, 'STARTING', '1'], 0, true, 1], self::inApp($target, <<<'PHP'
        boot();
        $charge = static fn (): array => post('/fines/charge-fine', ['id' => 'f1', 'loanId' => 'l1', 'readerId' => 'r1', 'amount' => 200]);
        $early = $charge();
        $stored = count(events());
        started();
        return [[$early['status'], $early['body']['details']['errorCode'] ?? null, $early['headers']['retry-after'][0] ?? null], $stored, $charge()['status'] < 300, count(events())];
        PHP));
    }

    // blueprint-test: R7-10.old-heartbeat-is-removed-before-the-probe
    #[DataProvider('targets')]
    public function testTheBeatOfAnEarlierWorkerIsGoneBeforeTheStoresAnswer(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $silent = stream_socket_server('tcp://127.0.0.1:0');
            $at = stream_socket_get_name($silent, false);
            touch($app->env['OPS_HEARTBEAT'], time() - 1);
            $alive = [$app->ops(...self::ALIVE)['code']];
            $worker = $app->start(['php', 'bin/console', 'app:worker', '--no-debug'], ['ESDB_URL' => 'http://' . $at, 'DATABASE_URL' => 'postgresql://app:app@' . $at . '/app']);
            try {
                $held = stream_socket_accept($silent, 30);
                self::assertNotFalse($held, $worker->log());
                // the probe is open now and has no answer yet
                clearstatcache();
                $gone = !is_file($app->env['OPS_HEARTBEAT']);
                $alive[] = $app->ops(...self::ALIVE)['code'];
                self::assertSame([[0, 1], true, false], [$alive, $gone, str_contains($worker->log(), 'Waiting for')]);
            } finally {
                $worker->stop(SIGKILL);
            }
        }, '0008-query-parameters');
    }

    // blueprint-test: P1002-13.alive-reads-the-heartbeat
    #[DataProvider('targets')]
    public function testAliveGoesByTheAgeOfTheHeartbeatOnly(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $at = static function (int $age) use ($app): int {
                touch($app->env['OPS_HEARTBEAT'], time() - $age);

                return $app->ops(...self::ALIVE)['code'];
            };
            $codes = [$at(1)];
            $app->ask(self::KIT . <<<'PHP'
            stored()->ensure(['companies_1' => 'beginning'], static fn (): ?int => null);
            stored()->write('companies_1', ['state' => 'halted', 'event_id' => '1', 'event_type' => 't', 'error' => 'x', 'attempts' => 3]);
            PHP);
            $codes[] = $at(1);
            $status = $app->ops('status')['code'];
            $codes[] = $at(31);
            unlink($app->env['OPS_HEARTBEAT']);
            $codes[] = $app->ops(...self::ALIVE)['code'];
            self::assertSame([[0, 0, 1, 1], 1], [$codes, $status]);
        }, '0009-search-index');
    }

    // blueprint-test: P1002-3.unreadable-status-is-error
    #[DataProvider('targets')]
    public function testAStatusThatCannotBeReadIsShownAsError(string $target): void
    {
        self::assertSame([['OK', 'OK'], 200, ['ERROR', 'ERROR']], self::inApp($target, <<<'PHP'
        boot();
        started();
        $states = static fn (array $answer): array => [$answer['body']['status']['subscriptions'], $answer['body']['status']['processes']];
        $before = $states(get('/health'));
        failMongo(['find', 'aggregate', 'count'], 100, ['errorCode' => 13]);
        try {
            $after = get('/health');
        } finally {
            failMongo(['find'], 0, []);
        }
        return [$before, $after['status'], $states($after)];
        PHP));
    }

    // blueprint-test: S3-app.read-store-probe-needs-the-login
    #[DataProvider('targets')]
    public function testTheProbeOfTheReadStoreNeedsALoginWithRights(string $target): void
    {
        $admin = Stores::variable('ESDM_IT_MONGO_AUTH_URL');
        self::assertSame(['passes', 'misconfigured', 'misconfigured', 'misconfigured'], self::inApp($target, <<<'PHP'
        use App\Shared\Console\BootCommand;
        use App\Shared\Ops\BootRefused;
        boot();
        $user = 'u' . bin2hex(random_bytes(4));
        $users = (new MongoDB\Client($input))->selectDatabase('admin');
        $users->command(['createUser' => $user, 'pwd' => 'pw', 'roles' => [['role' => 'read', 'db' => 'elsewhere']]]);
        $at = static fn (string $login): string => preg_replace('#//[^@/]*@#', '//' . $login, $input);
        try {
            return array_map(static function (string $url): string {
                try {
                    BootCommand::probeStores(store(), (new MongoDB\Client($url))->selectDatabase('app'), static fn (string $line) => throw new RuntimeException($line));
                } catch (BootRefused $e) {
                    return str_contains($e->getMessage(), 'configuration error: readStore') ? 'misconfigured' : $e->getMessage();
                }
                return 'passes';
            }, [$input, $at(''), $at('root:wrong@'), $at($user . ':pw@')]);
        } finally {
            $users->command(['dropUser' => $user]);
        }
        PHP, $admin, '0008-query-parameters'));
    }

    // blueprint-test: R4-1.insufficient-privilege-at-boot-exits-78
    public function testARoleWithoutAnyGrantOnTheStoreEndsTheBootWith78(): void
    {
        self::withApp(App::POSTGRES, static function (App $app): void {
            $role = 'bare_' . bin2hex(random_bytes(4));
            $app->ask(self::KIT . 'boot(); change("CREATE ROLE ' . $role . ' LOGIN PASSWORD \'pw\'");');
            $bare = (string) preg_replace('#//[^@/]*@#', '//' . $role . ':pw@', $app->env['DATABASE_URL']);
            try {
                [$code, $output] = $app->run(['php', 'bin/console', 'app:worker', '--no-debug'], ['DATABASE_URL' => $bare]);
                self::assertSame(78, $code, $output);
                self::assertStringContainsString('configuration error: eventStore', $output);
                self::assertStringContainsString('42501', $output);
            } finally {
                $app->ask(self::KIT . 'change("DROP ROLE ' . $role . '");');
            }
        }, '0008-query-parameters');
    }

    // A connection lost at any point must not end the worker.
    public function testALostPostgresConnectionNeverEndsTheWorker(): void
    {
        self::assertSame([60, true], self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        $proxy = new Proxy(getenv('DATABASE_URL'));
        $worker = proc_open(['php', 'bin/console', 'app:worker', '--no-debug'], [1 => ['file', Kit\notes() . '.worker', 'w'], 2 => ['redirect', 1]], $pipes, Kit\kernel()->getProjectDir(), ['DATABASE_URL' => $proxy->url] + getenv());
        until(static fn (): bool => is_file(getenv('OPS_HEARTBEAT')));
        for ($n = 0; $n < 60; $n++) {
            append('/fine/f' . $n, 'library.fine.fine-charged', ['id' => 'f' . $n, 'loanId' => 'l', 'readerId' => 'r' . $n, 'amount' => 1, 'status' => 'open']);
            if ($n % 5 === 0) {
                $proxy->cut();
            }
            usleep(37_000 * ($n % 5));
        }
        until(static fn (): bool => rows('rm_fines')->countDocuments() === 60, 60_000);
        $running = proc_get_status($worker)['running'];
        proc_terminate($worker);
        proc_close($worker);
        return [rows('rm_fines')->countDocuments(), $running];
        PHP));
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
