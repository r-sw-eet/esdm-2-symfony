<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Adapter\Common\FrankenPhp;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Both targets ship one production image: FrankenPHP in worker mode, prod env, no debug, an
 * optimized autoloader and a warmed container. The background consoles keep their commands.
 */
final class ProductionServerTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function targets(): array
    {
        return ['postgres' => ['pg'], 'esdb' => ['esdb']];
    }

    #[DataProvider('targets')]
    public function testTheImageRunsFrankenPhpInWorkerModeNotThePhpDevServer(string $target): void
    {
        $dockerfile = Fixtures::files('todo', $target)['Dockerfile'];

        self::assertStringNotContainsString('php -S', $dockerfile);
        self::assertStringNotContainsString('"-S"', $dockerfile);
        self::assertMatchesRegularExpression('/^FROM dunglas\/frankenphp:\S+$/m', $dockerfile);
        self::assertStringContainsString('FRANKENPHP_CONFIG="worker /app/public/index.php"', $dockerfile);
        self::assertStringContainsString('SERVER_NAME=:' . FrankenPhp::PORT, $dockerfile);
        self::assertStringContainsString('EXPOSE ' . FrankenPhp::PORT, $dockerfile);
        self::assertStringContainsString('CMD ["/app/bin/role"]', $dockerfile);
        self::assertStringContainsString('frankenphp run --config /etc/frankenphp/Caddyfile', Fixtures::files('todo', $target)['bin/role']);
    }

    #[DataProvider('targets')]
    public function testTheImageIsBuiltForProductionWithoutDebug(string $target): void
    {
        $files = Fixtures::files('todo', $target);
        $dockerfile = $files['Dockerfile'];

        self::assertStringContainsString('APP_ENV=prod', $dockerfile);
        self::assertStringContainsString('APP_DEBUG=0', $dockerfile);
        self::assertDoesNotMatchRegularExpression('/APP_ENV=dev|APP_DEBUG=1/', $dockerfile);
        // what an operator writes beside the compose file stays out of the image
        self::assertMatchesRegularExpression('/^\.env\*$/m', $files['.dockerignore']);
        self::assertStringContainsString('--no-dev --classmap-authoritative', $dockerfile);
        self::assertStringContainsString('php bin/console cache:warmup', $dockerfile);
        self::assertStringContainsString('php.ini-production', $dockerfile);
        // the cache is warmed in the image, so the stamp check would only cost a stat per file
        self::assertStringContainsString('opcache.validate_timestamps = 0', $files['docker/php/app.ini']);
        self::assertStringContainsString('opcache.preload = /app/config/preload.php', $files['docker/php/app.ini']);
        self::assertStringContainsString('App_KernelProdContainer.preload.php', $files['config/preload.php']);
    }

    #[DataProvider('targets')]
    public function testEveryComposeServiceRunsInProdOnTheSamePort(string $target): void
    {
        $compose = Yaml::parse(Fixtures::files('todo', $target)['compose.yaml']);

        self::assertSame(['8080:' . FrankenPhp::PORT], $compose['services']['api']['ports']);
        foreach ($compose['services'] as $name => $service) {
            if (!isset($service['build'])) {
                continue;
            }
            self::assertSame('prod', $service['environment']['APP_ENV'], "$name runs in prod");
            self::assertSame('0', $service['environment']['APP_DEBUG'], "$name runs without debug");
        }
    }

    /**
     * Catches a split that is not one image in two roles (1001 M16): an api and a worker service from the
     * same build, told apart by APP_ROLE alone, the worker without ports and checked by `ops status --alive`.
     */
    #[DataProvider('targets')]
    public function testOneImageRunsAsApiAndAsWorker(string $target): void
    {
        $services = Yaml::parse(Fixtures::files('trials', $target)['compose.yaml'])['services'];

        self::assertSame(['eventstore', 'readstore', 'api', 'worker'], array_keys($services), $target);
        self::assertSame($services['api']['build'], $services['worker']['build']);
        // two builds without one shared tag run two digests, not one image in two roles
        self::assertSame('${COMPOSE_PROJECT_NAME:-trials}-app', $services['api']['image'] ?? null, $target);
        self::assertSame($services['api']['image'], $services['worker']['image'] ?? null, $target);
        self::assertSame('api', $services['api']['environment']['APP_ROLE']);
        self::assertSame('worker', $services['worker']['environment']['APP_ROLE']);
        self::assertSame(array_diff_key($services['api']['environment'], ['APP_ROLE' => 1]), array_diff_key($services['worker']['environment'], ['APP_ROLE' => 1]));
        self::assertArrayNotHasKey('ports', $services['worker']);
        self::assertArrayNotHasKey('command', $services['worker']);
        self::assertSame(['CMD', 'ops', 'status', '--alive'], $services['worker']['healthcheck']['test']);
        foreach (['api', 'worker'] as $role) {
            self::assertSame('unless-stopped', $services[$role]['restart'], $role);
        }
        $entry = Fixtures::files('trials', $target)['bin/role'];
        self::assertStringContainsString('php bin/console app:worker', $entry);
        // an unset role is never a silent all
        self::assertStringContainsString('exit 64', $entry);
        if (is_executable('/bin/bash')) {
            // the emitted script itself, run as the image runs it: an unset or unknown role ends with 64 before any work
            $script = (string) tempnam(sys_get_temp_dir(), 'role');
            file_put_contents($script, $entry);
            foreach (['unset' => null, 'unknown' => 'both'] as $case => $role) {
                $env = array_diff_key(getenv(), ['APP_ROLE' => 1]) + ($role === null ? [] : ['APP_ROLE' => $role]);
                $process = proc_open(['/bin/bash', $script], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $pipes, null, $env);
                $error = (string) stream_get_contents($pipes[2]);
                self::assertSame(64, proc_close($process), $case . ': ' . $error);
                self::assertStringContainsString('APP_ROLE must be api, worker or all', $error, $case);
            }
            unlink($script);
        }
    }

    /**
     * Catches an api that takes commands before the worker has set its start positions: a first start
     * begins at the feed's end, so a command sent in that gap was never handled.
     */
    #[DataProvider('targets')]
    public function testTheApiWaitsUntilTheWorkerHoldsItsStartPositions(string $target): void
    {
        $services = Yaml::parse(Fixtures::files('trials', $target)['compose.yaml'])['services'];
        self::assertSame(['condition' => 'service_healthy'], $services['api']['depends_on']['worker'], $target);
        $worker = Fixtures::files('trials', $target)['src/Shared/Console/WorkerCommand.php'];
        // the supervisor beats only once every position is set, and the healthcheck reads the beat
        self::assertMatchesRegularExpression("/subscriptions->ensure\(\[[^\n]*'pm_trial_expiry_1' => '/", $worker);
        self::assertLessThan(strpos($worker, 'new Supervisor('), strpos($worker, '$this->start();'), $target);
    }

    public function testTheRuntimeVersionHasTheBuiltInWorkerRunner(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $composer = json_decode(Fixtures::files('todo', $target)['composer.json'], true);
            self::assertSame('^7.4', $composer['require']['symfony/runtime'], $target);
        }
    }
}
