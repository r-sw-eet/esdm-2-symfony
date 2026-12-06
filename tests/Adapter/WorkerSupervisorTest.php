<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * The worker's process tree (1001 section "Heartbeat"): a lane that ends stops the beat and ends the
 * worker with exit 1, so compose restarts it; the beat of an earlier worker is gone before the stores are probed.
 */
final class WorkerSupervisorTest extends TestCase
{
    private const NS = 'WorkerSupervisorTest\\Ops';

    private string $beat = '';

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('needs proc_open');
        }
        $runtime = dirname(__DIR__, 2) . '/runtime/Shared/Ops/';
        Fixtures::load((string) file_get_contents($runtime . 'Heartbeat.php'), self::NS, 'Heartbeat');
        Fixtures::load((string) file_get_contents($runtime . 'Supervisor.php'), self::NS, 'Supervisor');
        $this->beat = (string) tempnam(sys_get_temp_dir(), 'beat');
    }

    protected function tearDown(): void
    {
        @unlink($this->beat);
    }

    /** Catches a worker that starts a lane again in place and keeps beating, so nothing above it ever sees the lane end. */
    public function testALaneThatEndsStopsTheBeatAndEndsTheWorkerWithExitOne(): void
    {
        $class = self::NS . '\\Supervisor';
        $log = [];
        $marker = (string) tempnam(sys_get_temp_dir(), 'lane');
        $supervisor = new $class([
            // a feed that runs on, and one that ends on its own (cleanly, which counts as much as a crash)
            'runs' => [PHP_BINARY, '-r', 'file_put_contents(' . var_export($marker, true) . ', (string) getmypid()); sleep(60);'],
            'ends' => [PHP_BINARY, '-r', 'usleep(1500000);'],
        ], static function (string $line) use (&$log): void {
            $log[] = $line;
        }, $this->beat);

        $began = microtime(true);
        $code = $supervisor->run();

        self::assertSame(1, $code, implode("\n", $log));
        self::assertLessThan(10.0, microtime(true) - $began, 'the worker ends when the lane ends, not after the stale beat');
        self::assertFileDoesNotExist($this->beat, 'the beat stops at once, so `ops status --alive` fails');
        $pid = (int) file_get_contents($marker);
        @unlink($marker);
        self::assertGreaterThan(0, $pid);
        usleep(200_000);
        self::assertFalse(file_exists('/proc/' . $pid) && !str_contains((string) @file_get_contents('/proc/' . $pid . '/stat'), ') Z '), 'the other lanes end with the worker');
        self::assertNotEmpty(array_filter($log, static fn (string $line): bool => str_contains($line, 'ends')), implode("\n", $log));
    }

    /** Catches a worker that would let an earlier worker's fresh beat speak for it while it waits for its stores. */
    public function testTheWorkerRemovesAnEarlierBeatBeforeItProbesItsStores(): void
    {
        foreach (['esdb', 'postgres'] as $target) {
            $worker = Fixtures::files('library', $target)['src/Shared/Console/WorkerCommand.php'];
            $stop = strpos($worker, 'Heartbeat::stop();');
            self::assertNotFalse($stop, $target);
            self::assertLessThan(strpos($worker, 'BootCommand::probeStores('), $stop, $target);
        }
    }
}
