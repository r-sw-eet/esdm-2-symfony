<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Generator;

use Esdm\Generator\Adapter\Common\FrankenPhp;
use Esdm\Generator\Tests\Live\App;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The two compose files of an app as `docker compose` reads them: one to deploy, both for local work. */
final class ComposeTest extends TestCase
{
    private const SECRETS = [App::ESDB => 'ESDB_API_TOKEN', App::POSTGRES => 'POSTGRES_PASSWORD'];
    private const STORE_PORTS = [App::ESDB => 3000, App::POSTGRES => 5432];

    private string $dir;
    private string $project;

    protected function setUp(): void
    {
        $this->project = (getenv('ESDM_IT_PREFIX') ?: 'esdm-symfony-it') . '-' . bin2hex(random_bytes(4));
        $this->dir = sys_get_temp_dir() . '/' . $this->project;
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array<string, array{0: string}> */
    public static function targets(): array
    {
        return array_combine(App::TARGETS, array_map(static fn (string $target): array => [$target], App::TARGETS));
    }

    // blueprint-test: R7-12.one-token-for-store-app-and-healthcheck
    public function testTheStoreItsHealthcheckTheApiAndTheWorkerHaveOneToken(): void
    {
        $this->write('library', App::ESDB);
        $services = $this->config([]);
        $flag = array_values(preg_grep('/^--api-token=/', $services['eventstore']['command']))[0] ?? '';
        $token = substr($flag, strlen('--api-token='));
        self::assertGreaterThanOrEqual(32, strlen($token));
        self::assertContains($token, $services['eventstore']['healthcheck']['test']);
        self::assertSame([$token, $token], [$services['api']['environment']['ESDB_API_TOKEN'], $services['worker']['environment']['ESDB_API_TOKEN']]);
    }

    // blueprint-test: R10-18.compose-is-safe-to-deploy
    #[DataProvider('targets')]
    public function testOnlyTheOverrideFileSwitchesTheConsoleOn(string $target): void
    {
        $this->write('courses', $target);
        self::assertStringNotContainsString('DEV_CONSOLE', (string) file_get_contents($this->dir . '/compose.yaml'));
        $switch = static fn (array $services): array => array_filter(array_map(static fn (array $s): mixed => $s['environment']['DEV_CONSOLE'] ?? null, $services), static fn (mixed $v): bool => $v !== null);
        self::assertSame(['api' => 'true'], $switch($this->config([])));
        self::assertSame([], $switch($this->config(['-f', 'compose.yaml'], [self::SECRETS[$target] => 'x'])));
    }

    // blueprint-test: R11-22.compose-waits-for-the-stop
    #[DataProvider('targets')]
    public function testComposeWaits15SecondsForTheStop(string $target): void
    {
        $this->write('library', $target);
        $services = $this->config(['-f', 'compose.yaml'], [self::SECRETS[$target] => 'x']);
        self::assertSame(['15s', '15s'], [$services['api']['stop_grace_period'], $services['worker']['stop_grace_period']]);
    }

    // blueprint-test: R11-23.compose-needs-its-secret
    #[DataProvider('targets')]
    public function testComposeStartsNothingWithoutItsSecretAndBothFilesNeedNone(string $target): void
    {
        $files = $this->write('library', $target);
        self::assertArrayNotHasKey('.env', $files, 'compose reads it by itself');
        $name = self::SECRETS[$target];
        $secret = bin2hex(random_bytes(24));
        $alone = ['-f', 'compose.yaml'];
        try {
            [$code, $said] = $this->compose([...$alone, 'up', '-d', '--wait', 'eventstore']);
            self::assertNotSame(0, $code, $said);
            self::assertStringContainsString($name, $said);
            [$code, $said] = $this->compose([...$alone, 'up', '-d', '--wait', '--wait-timeout', '10', 'eventstore'], [$name => '']);
            self::assertNotSame(0, $code, $said);
            [$code, $said] = $this->compose([...$alone, 'up', '-d', '--wait', 'eventstore'], [$name => $secret]);
            self::assertSame(0, $code, $said);
        } finally {
            $this->compose([...$alone, 'down', '-v', '--remove-orphans'], [$name => $secret]);
        }
        $ports = static fn (array $services): array => array_map(static fn (array $s): array => array_map(static fn (array $p): string => ($p['host_ip'] ?? '*') . ':' . $p['target'], $s['ports'] ?? []), $services);
        $deployed = $this->config($alone, [$name => $secret]);
        self::assertEquals(['eventstore' => [], 'readstore' => [], 'api' => ['*:' . FrankenPhp::PORT], 'worker' => []], $ports($deployed));
        $local = $this->config([]);
        self::assertEquals(['eventstore' => ['127.0.0.1:' . self::STORE_PORTS[$target]], 'readstore' => ['127.0.0.1:27017'], 'api' => ['127.0.0.1:' . FrankenPhp::PORT], 'worker' => []], $ports($local));
        $own = $target === App::ESDB ? (string) $local['api']['environment']['ESDB_API_TOKEN'] : (string) $local['eventstore']['environment']['POSTGRES_PASSWORD'];
        self::assertNotSame('', $own);
        self::assertStringNotContainsString($target === App::ESDB ? $own : ':' . $own . '@', (string) file_get_contents($this->dir . '/compose.yaml'));
        foreach (['api', 'worker'] as $role) {
            foreach ([[$deployed, $secret], [$local, $own]] as [$services, $value]) {
                $env = $services[$role]['environment'];
                self::assertSame($target === App::ESDB ? $value : 'postgresql://app:' . $value . '@eventstore:5432/app', $env['ESDB_API_TOKEN'] ?? $env['DATABASE_URL'], $role);
            }
        }
        self::assertStringContainsString('MongoDB has no login', $files['README.md']);
    }

    /** @return array<string, string> */
    private function write(string $example, string $target): array
    {
        $files = App::files($example, $target);
        foreach (array_filter($files, static fn (string $path): bool => !str_contains($path, '/'), ARRAY_FILTER_USE_KEY) as $path => $text) {
            file_put_contents($this->dir . '/' . $path, $text);
        }

        return $files;
    }

    /** @param list<string> $files @param array<string, string> $env @return array<string, array<string, mixed>> the services */
    private function config(array $files, array $env = []): array
    {
        [$code, $said] = $this->compose([...$files, 'config', '--format', 'json'], $env);
        self::assertSame(0, $code, $said);

        return json_decode(substr($said, (int) strpos($said, '{')), true, 512, JSON_THROW_ON_ERROR)['services'];
    }

    /** @param list<string> $arguments @param array<string, string> $env @return array{0: int, 1: string} */
    private function compose(array $arguments, array $env = []): array
    {
        $process = proc_open(['docker', 'compose', '-p', $this->project, ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->dir . '/said', 'w'], 2 => ['redirect', 1]], $pipes, $this->dir, $env + array_diff_key(getenv(), array_flip(self::SECRETS)));
        self::assertIsResource($process);

        return [proc_close($process), (string) file_get_contents($this->dir . '/said')];
    }
}
