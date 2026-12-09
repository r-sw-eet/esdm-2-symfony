<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\Ops\Telemetry;

/**
 * The processes the runner hands its tasks to. PHP has no threads, so each is a child forked before the runner opens
 * any store connection: a forked connection closed in a child would end the session of its parent.
 */
final class Pool
{
    /** @var array<int, resource> the runner's end of each socket, by process */
    private array $sockets = [];
    /** @var array<int, int> */
    private array $pids = [];
    /** @var array<int, string> bytes read, not yet a whole message */
    private array $buffers = [];
    /** @var array<int, true> */
    private array $idle = [];

    /** @var resource|null the socket of this process, when it is one of the pool */
    private static $own = null;

    /**
     * Forks `$count` processes that run `$work(task)`, one task at a time, and one that runs `$feed(socket)`.
     *
     * @param \Closure(array<string, mixed>): mixed $work
     * @param \Closure(resource): void $feed
     */
    public function __construct(int $count, \Closure $work, \Closure $feed)
    {
        // an event may be larger than the memory limit of a request; the container bounds the worker
        ini_set('memory_limit', '-1');
        for ($i = 0; $i < $count; $i++) {
            $this->fork($i, static function ($socket) use ($work): void {
                $buffer = '';
                while (($task = self::receive($socket, $buffer)) !== null) {
                    if (isset($task['stop'])) {
                        continue;
                    }
                    try {
                        $answer = ['ok' => true, 'value' => $work($task)];
                    } catch (\Throwable $e) {
                        [$kind, $text] = Failure::reading($e);
                        $answer = ['ok' => false, 'kind' => $kind, 'text' => $text];
                    }
                    self::send($socket, $answer);
                    Telemetry::exportIfDue();
                }
            });
            $this->idle[$i] = true;
        }
        $this->fork($count, $feed);
    }

    /** They end with the runner: a task still under way is handled again from the cursor. */
    public function __destruct()
    {
        foreach ($this->pids as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }

    public function free(): ?int
    {
        return array_key_first($this->idle);
    }

    /** @param array<string, mixed> $task */
    public function start(int $process, array $task): void
    {
        unset($this->idle[$process]);
        self::send($this->sockets[$process], $task);
    }

    /** Tells the processes that work to begin nothing more; they finish what they do. */
    public function stop(): void
    {
        foreach (array_keys(array_diff_key($this->sockets, $this->idle, [array_key_last($this->sockets) => true])) as $process) {
            self::send($this->sockets[$process], ['stop' => true]);
        }
    }

    /** In a process of the pool: whether the runner has told it to stop. While a task runs nothing else is sent. */
    public static function toldToStop(): bool
    {
        $read = [self::$own];
        $none = null;

        return self::$own !== null && @stream_select($read, $none, $none, 0) > 0;
    }

    /** @param array<string, mixed> $request */
    public function askFeed(array $request): void
    {
        self::send($this->sockets[array_key_last($this->sockets)], $request);
    }

    /**
     * Waits up to $ms for an answer and hands over each one that came.
     *
     * @param \Closure(int, array<string, mixed>): void $answered process and answer
     * @param \Closure(array<string, mixed>): void $fed
     */
    public function poll(int $ms, \Closure $answered, \Closure $fed): void
    {
        $read = $this->sockets;
        $none = null;
        if (@stream_select($read, $none, $none, intdiv($ms, 1000), ($ms % 1000) * 1000) < 1) {
            return;
        }
        foreach ($read as $process => $socket) {
            $chunk = fread($socket, 1 << 20);
            if ($chunk === '' || $chunk === false) {
                throw new \RuntimeException(sprintf('process %d of the pool ended', $this->pids[$process]));
            }
            $this->buffers[$process] .= $chunk;
            while (($message = self::take($this->buffers[$process])) !== null) {
                if ($process === array_key_last($this->sockets)) {
                    $fed($message);
                } else {
                    $this->idle[$process] = true;
                    $answered($process, $message);
                }
            }
        }
    }

    /**
     * @param resource $socket
     * @param array<string, mixed> $message
     */
    public static function send($socket, array $message): void
    {
        $bytes = serialize($message);
        $frame = pack('N', strlen($bytes)) . $bytes;
        for ($written = 0; $written < strlen($frame); $written += $n) {
            $n = @fwrite($socket, substr($frame, $written));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('a socket of the pool closed');
            }
        }
    }

    /**
     * @param resource $socket
     * @param float|null $seconds how long to wait; null waits as long as it takes
     * @return array<string, mixed>|null the next message; null when there was none in time
     */
    public static function receive($socket, string &$buffer, ?float $seconds = null): ?array
    {
        while (($message = self::take($buffer)) === null) {
            $read = [$socket];
            $none = null;
            $ready = @stream_select($read, $none, $none, $seconds === null ? null : (int) $seconds, $seconds === null ? null : (int) (fmod($seconds, 1) * 1e6));
            if ($ready === 0) {
                return null;
            }
            if ($ready === false) {
                continue;
            }
            $chunk = fread($socket, 1 << 20);
            if ($chunk === '' || $chunk === false) {
                // the runner is gone
                self::end();
            }
            $buffer .= $chunk;
        }

        return $message;
    }

    /** @param \Closure(resource): void $life */
    private function fork(int $process, \Closure $life): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        foreach ($pair ?: [] as $end) {
            stream_set_chunk_size($end, 1 << 20);
        }
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pair === false || $pid === -1) {
            throw new \RuntimeException('a process of the pool could not be forked');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            // an inherited end of another process would keep that one from seeing the runner go
            array_map(fclose(...), $this->sockets);
            pcntl_signal(SIGTERM, SIG_IGN);
            pcntl_signal(SIGINT, SIG_IGN);
            self::$own = $pair[1];
            try {
                $life($pair[1]);
            } catch (\Throwable $e) {
                fwrite(STDERR, 'CRITICAL a process of the pool ended: ' . Failure::reading($e)[1] . PHP_EOL);
            }
            self::end();
        }
        fclose($pair[1]);
        stream_set_blocking($pair[0], true);
        $this->sockets[$process] = $pair[0];
        $this->pids[$process] = $pid;
        $this->buffers[$process] = '';
    }

    /** Without the shutdown functions and destructors of what the runner built. */
    private static function end(): never
    {
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    /** @return array<string, mixed>|null the next whole message, cut from the buffer */
    private static function take(string &$buffer): ?array
    {
        if (strlen($buffer) < 4) {
            return null;
        }
        $length = (int) unpack('N', $buffer)[1];
        if (strlen($buffer) < 4 + $length) {
            return null;
        }
        $message = unserialize(substr($buffer, 4, $length));
        $buffer = substr($buffer, 4 + $length);

        return (array) $message;
    }
}
