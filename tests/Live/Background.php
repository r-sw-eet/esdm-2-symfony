<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

/** A process of an app that runs beside the test. */
final class Background
{
    /** @var resource */
    private $process;

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    public function __construct(array $command, string $dir, array $env, private readonly string $log)
    {
        // a process group of its own, so stopping it leaves no child behind
        $process = proc_open(['setsid', ...$command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $dir, $env);
        $this->process = $process === false ? throw new \RuntimeException('cannot start ' . implode(' ', $command)) : $process;
    }

    public function log(): string
    {
        return (string) file_get_contents($this->log);
    }

    public function running(): bool
    {
        return proc_get_status($this->process)['running'];
    }

    /** @param bool $all every process of it, not only the first */
    public function signal(int $signal, bool $all = false): void
    {
        $pid = proc_get_status($this->process)['pid'];
        posix_kill($all ? -$pid : $pid, $signal);
    }

    /** @return int|null the exit code, 128 and the number after a signal; null when it still runs after that time */
    public function wait(int $seconds): ?int
    {
        for ($until = microtime(true) + $seconds; $this->running(); usleep(10_000)) {
            if (microtime(true) > $until) {
                return null;
            }
        }
        $status = proc_get_status($this->process);

        return $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
    }

    /** @return array<int, string> the command line of every process of the group, by pid */
    public function processes(): array
    {
        $out = [];
        foreach (glob('/proc/[0-9]*') ?: [] as $process) {
            $pid = (int) basename($process);
            $line = (string) @file_get_contents($process . '/cmdline');
            if ($line !== '' && posix_getpgid($pid) === proc_get_status($this->process)['pid']) {
                $out[$pid] = strtr($line, "\0", ' ');
            }
        }

        return $out;
    }

    /** @return int the exit code */
    public function stop(int $signal = SIGTERM): int
    {
        $status = proc_get_status($this->process);
        if ($status['running']) {
            posix_kill($signal === SIGKILL ? -$status['pid'] : $status['pid'], $signal);
            $until = microtime(true) + 10;
            while (($status = proc_get_status($this->process))['running'] && microtime(true) < $until) {
                usleep(10_000);
            }
        }
        // also what a leader that is gone left behind
        @posix_kill(-$status['pid'], SIGKILL);
        proc_close($this->process);

        return $status['exitcode'];
    }
}
