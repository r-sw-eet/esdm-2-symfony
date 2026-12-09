<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * Rows of the family blueprint that show in the emitted app's files (names, constants, compose), on
 * both targets. Behaviour rows are proven by the real-store tests and the bench checks.
 */
final class BlueprintTest extends TestCase
{
    /** Catches a read store database named after the app: the family and its tools read `app`. */
    public function testTheReadStoreDatabaseIsApp(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $files = Fixtures::files('library', $target);
            self::assertSame(2, substr_count($files['compose.yaml'], 'MONGO_DB: "app"'), "$target compose: api and worker");
        }
    }

    /** Catches app containers without the family budget, an api without a healthcheck or the old cadence. */
    public function testEveryAppContainerCarriesTheLimitAndTheHealthcheckCadence(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $files = Fixtures::files('library', $target);
            $compose = $files['compose.yaml'];
            foreach (['api', 'worker'] as $role) {
                $start = strpos($compose, "\n  $role:\n");
                self::assertNotFalse($start, "$target $role");
                $next = strpos($compose, "\n  ", $start + 4 + strlen($role));
                $block = substr($compose, $start, ($next === false ? strlen($compose) : (int) strpos($compose, "\n\n", $start + 1)) - $start);
                self::assertStringContainsString("    cpus: \"2\"\n    mem_limit: 1g\n", $block, "$target $role limit");
                self::assertStringContainsString("healthcheck:", $block, "$target $role healthcheck");
                self::assertStringContainsString("interval: 30s\n      timeout: 5s\n      retries: 3\n      start_period: 120s\n      start_interval: 1s", $block, "$target $role cadence");
            }
            self::assertStringContainsString("APP_CPUS: \"2\"", $compose, "$target api threads");
            self::assertStringContainsString("db.adminCommand('ping').ok", $compose, "$target readstore probe");
            self::assertStringContainsString('num_threads ${threads}', $files['bin/role'], "$target HTTP threads from APP_CPUS");
            // as nimbus's 10 command connections: up to 10 requests wait on the stores at once
            self::assertStringContainsString('max_threads 10', $files['bin/role'], "$target HTTP threads grow to 10");
        }
    }
}
