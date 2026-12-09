<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/**
 * The worker role's process tree: one child per subscription lane (so a slow one never holds up the
 * others) and the heartbeats. A lane never ends on its own: when one ends, cannot start or stands still, the beat
 * stops and the worker ends with exit 1, so compose starts it again (1001 section 2).
 */
final class Supervisor
{
    private const BEAT_SECONDS = 5;

    /** A loop without a sign of life for this long stands still. */
    private const STANDSTILL_SECONDS = 30;

    private const TURN_MS = 200;

    /** What a lane may take to stop, a little more than it gives itself. */
    private const STOP_SECONDS = 9;

    /** @var array<string, array{process: resource, signs: resource, turns: array<string, int>}> */
    private array $running = [];

    private bool $stopping = false;

    /** Alarms since the last turn of this loop. */
    private int $alarms = 0;

    /**
     * @param array<string, list<string>> $children argv per lane
     * @param \Closure(string): void $log
     * @param list<array{0: string, 1: int, 2: \Closure(): void}> $chores name, ms between two runs and what runs, first at the start; a failure waits for the next time
     */
    public function __construct(
        private readonly array $children,
        private readonly \Closure $log,
        private readonly ?string $heartbeat = null,
        private readonly array $chores = [],
    ) {
    }

    public function run(): int
    {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }
        pcntl_signal(SIGALRM, $this->alarmed(...));
        pcntl_alarm(self::BEAT_SECONDS);
        $ended = null;
        foreach (array_keys($this->children) as $lane) {
            $ended ??= $this->start($lane);
        }
        $beat = 0.0;
        $done = [];
        while (!$this->stopping && $ended === null) {
            $this->alarms = 0;
            if (microtime(true) - $beat >= self::BEAT_SECONDS) {
                Heartbeat::beat($this->heartbeat);
                $beat = microtime(true);
            }
            foreach ($this->chores as $n => [$name, $everyMs, $chore]) {
                if ((microtime(true) - ($done[$n] ?? -INF)) * 1000 >= $everyMs) {
                    $done[$n] = microtime(true);
                    try {
                        $chore();
                    } catch (\Throwable $e) {
                        ($this->log)($name . ' failed: ' . $e->getMessage());
                    }
                }
            }
            foreach (array_keys($this->running) as $lane) {
                $ended ??= $this->endOf($lane);
            }
            if ($ended === null) {
                usleep(self::TURN_MS * 1000);
            }
        }
        pcntl_alarm(0);
        Heartbeat::stop($this->heartbeat);
        if ($ended !== null) {
            ($this->log)($ended . '; the worker ends with it');
        }
        $this->stop();

        return $ended === null ? 0 : 1;
    }

    /** @return string|null why the lane could not start */
    private function start(string $lane): ?string
    {
        $process = proc_open(
            $this->children[$lane],
            [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR, LifeSign::DESCRIPTOR => ['pipe', 'w']],
            $pipes,
            null,
            [LifeSign::VARIABLE => '1'] + getenv(),
        );
        if ($process === false) {
            return sprintf('lane %s did not start', $lane);
        }
        stream_set_blocking($pipes[LifeSign::DESCRIPTOR], false);
        $this->running[$lane] = ['process' => $process, 'signs' => $pipes[LifeSign::DESCRIPTOR], 'turns' => [LifeSign::RUNNER => 0, LifeSign::FEED => 0]];

        return null;
    }

    /** @return string|null why the worker cannot go on with the lane */
    private function endOf(string $lane): ?string
    {
        $status = proc_get_status($this->running[$lane]['process']);
        if (!$status['running']) {
            unset($this->running[$lane]);

            return sprintf('lane %s ended with code %d', $lane, $status['exitcode']);
        }
        $signs = (string) fread($this->running[$lane]['signs'], 65536);
        foreach ($this->running[$lane]['turns'] as $loop => &$turns) {
            // turns of this loop and not the clock: a machine that slept is no standstill
            $turns = str_contains($signs, $loop) ? 0 : $turns + 1;
            if ($turns * self::TURN_MS >= self::STANDSTILL_SECONDS * 1000) {
                proc_terminate($this->running[$lane]['process'], SIGKILL);

                return sprintf('the %s of lane %s stands still for %d s', $loop === LifeSign::FEED ? 'feed' : 'loop', $lane, self::STANDSTILL_SECONDS);
            }
        }

        return null;
    }

    /** The watch over this loop itself. An alarm that was due while the process was paused comes once. */
    private function alarmed(): void
    {
        if (++$this->alarms * self::BEAT_SECONDS < self::STANDSTILL_SECONDS) {
            pcntl_alarm(self::BEAT_SECONDS);

            return;
        }
        ($this->log)(sprintf('the supervisor stands still for %d s; the worker ends itself', self::STANDSTILL_SECONDS));
        Heartbeat::stop($this->heartbeat);
        foreach ($this->running as $child) {
            proc_terminate($child['process'], SIGKILL);
        }
        exit(1);
    }

    private function stop(): void
    {
        foreach ($this->running as $child) {
            proc_terminate($child['process']);
        }
        for ($until = microtime(true) + self::STOP_SECONDS; microtime(true) < $until; usleep(20_000)) {
            if (array_filter($this->running, static fn (array $child): bool => proc_get_status($child['process'])['running']) === []) {
                return;
            }
        }
        foreach ($this->running as $lane => $child) {
            if (proc_get_status($child['process'])['running']) {
                ($this->log)(sprintf('lane %s did not stop in time', $lane));
                proc_terminate($child['process'], SIGKILL);
            }
        }
    }
}
