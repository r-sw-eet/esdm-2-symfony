<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/**
 * The worker role's process tree: one child per subscription lane (so a slow one never holds up the
 * others) and the heartbeat `ops status --alive` reads. A lane never ends on its own: when one does,
 * the beat stops and the worker ends with exit 1, so compose starts it again (1001 section 2).
 */
final class Supervisor
{
    private const BEAT_SECONDS = 5;

    /** @var array<string, array{process: resource, started: float}> */
    private array $running = [];

    private bool $stopping = false;

    /**
     * @param array<string, list<string>> $children argv per lane
     * @param \Closure(string): void $log
     */
    public function __construct(private readonly array $children, private readonly \Closure $log, private readonly ?string $heartbeat = null)
    {
    }

    public function run(): int
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function (): void {
                    $this->stopping = true;
                });
            }
        }
        foreach (array_keys($this->children) as $lane) {
            $this->start($lane);
        }
        $beat = 0.0;
        $ended = null;
        while (!$this->stopping && $ended === null) {
            if (microtime(true) - $beat >= self::BEAT_SECONDS) {
                Heartbeat::beat($this->heartbeat);
                $beat = microtime(true);
            }
            foreach ($this->running as $lane => $child) {
                $status = proc_get_status($child['process']);
                if (!$status['running']) {
                    proc_close($child['process']);
                    unset($this->running[$lane]);
                    $ended = sprintf('lane %s ended with code %d; the worker ends with it', $lane, $status['exitcode']);
                    break;
                }
            }
            if ($ended === null) {
                usleep(200_000);
            }
        }
        Heartbeat::stop($this->heartbeat);
        if ($ended !== null) {
            ($this->log)($ended);
        }
        foreach ($this->running as $child) {
            proc_terminate($child['process']);
        }
        foreach ($this->running as $child) {
            proc_close($child['process']);
        }

        return $ended === null ? 0 : 1;
    }

    private function start(string $lane): void
    {
        $process = proc_open($this->children[$lane], [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        if ($process === false) {
            ($this->log)(sprintf('lane %s did not start', $lane));

            return;
        }
        $this->running[$lane] = ['process' => $process, 'started' => microtime(true)];
    }
}
