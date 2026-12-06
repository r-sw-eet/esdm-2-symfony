<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\Ops\Telemetry;

/**
 * Keyed lanes (1001 M8): tasks of one key run in order, tasks of other keys beside them, IN_FLIGHT at
 * once; the worker's subscriptions share one pool, so it holds one feed connection and IN_FLIGHT lanes.
 * PHP has no threads, so each lane is a child process forked before the parent opens any store
 * connection (a forked connection closed in a child would end the parent's session).
 * A lane holds one task at a time; the queue behind it stays in the parent, so a halt drops it.
 */
final class Lanes
{
    public const IN_FLIGHT = 16;

    /** @var array<int, resource> the parent's end of every lane of this process, of every pool */
    private static array $parentEnds = [];

    /** @var list<resource> the parent's end of each lane's socket */
    private array $sockets = [];
    /** @var list<int> */
    private array $pids = [];
    /** @var list<list<array<string, mixed>>> tasks waiting per lane */
    private array $queues = [];
    /** @var list<bool> */
    private array $busy = [];
    /** @var list<string> bytes read per lane, not yet a whole message */
    private array $buffers = [];

    /**
     * Forks the lanes. A lane runs `$work(task, tell)` for each task and reports what it returns; `tell`
     * hands the parent a message and waits until the parent took it.
     *
     * @param \Closure(array<string, mixed>, \Closure(array<string, mixed>): void): mixed $work
     */
    public static function fork(\Closure $work, int $count = self::IN_FLIGHT): self
    {
        $lanes = new self();
        for ($lane = 0; $lane < $count; $lane++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new \RuntimeException('no socket pair for a lane');
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('a lane could not be forked');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                // a lane holding another lane's parent end would keep that lane from ever seeing it close
                foreach (self::$parentEnds as $other) {
                    fclose($other);
                }
                self::$parentEnds = [];
                self::serve($pair[1], $work);
            }
            fclose($pair[1]);
            self::$parentEnds[(int) $pair[0]] = $pair[0];
            $lanes->sockets[] = $pair[0];
            $lanes->pids[] = $pid;
            $lanes->queues[] = [];
            $lanes->busy[] = false;
            $lanes->buffers[] = '';
        }

        return $lanes;
    }

    /** The lanes end with their parent's pool: a task they still run is handled again from the cursor. */
    public function __destruct()
    {
        foreach ($this->sockets as $socket) {
            unset(self::$parentEnds[(int) $socket]);
            fclose($socket);
        }
        foreach ($this->pids as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        $this->sockets = [];
        $this->pids = [];
    }

    /** The lane a key runs on: one key always on the same lane, so its tasks keep their order. */
    public function laneOf(string $key): int
    {
        return (int) (hexdec(substr(md5($key), 0, 7)) % count($this->sockets));
    }

    /** @param array<string, mixed> $task */
    public function queue(string $key, array $task): void
    {
        $lane = $this->laneOf($key);
        $this->queues[$lane][] = $task;
        $this->feed($lane);
    }

    /** Whether any task runs or waits. */
    public function busy(): bool
    {
        foreach ($this->busy as $lane => $busy) {
            if ($busy || $this->queues[$lane] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drops the tasks not yet handed to their lane that $which picks (a halt, or a repair that reads
     * the stream again).
     *
     * @param \Closure(array<string, mixed>): bool $which
     */
    public function drop(\Closure $which): void
    {
        foreach (array_keys($this->queues) as $lane) {
            $this->queues[$lane] = array_values(array_filter($this->queues[$lane], static fn (array $task): bool => !$which($task)));
        }
    }

    /**
     * Waits up to $timeoutMs for the lanes to report, then hands each message to $on: a result
     * (`kind` result) frees its lane for the next task. A lane that ended ends the parent with it.
     *
     * @param \Closure(array<string, mixed>, int): void $on message and lane
     */
    public function poll(int $timeoutMs, \Closure $on): void
    {
        $read = $this->sockets;
        $none = null;
        if ($read === [] || @stream_select($read, $none, $none, intdiv($timeoutMs, 1000), ($timeoutMs % 1000) * 1000) < 1) {
            return;
        }
        foreach ($read as $socket) {
            $lane = (int) array_search($socket, $this->sockets, true);
            $chunk = fread($socket, 65536);
            if ($chunk === '' || $chunk === false) {
                pcntl_waitpid($this->pids[$lane], $status, WNOHANG);
                throw new \RuntimeException(sprintf('lane %d (pid %d) ended', $lane, $this->pids[$lane]));
            }
            $this->buffers[$lane] .= $chunk;
            while (($message = self::take($this->buffers[$lane])) !== null) {
                if (($message['kind'] ?? '') === 'result') {
                    $this->busy[$lane] = false;
                    $on($message, $lane);
                    $this->feed($lane);
                } else {
                    $on($message, $lane);
                    self::send($socket, ['kind' => 'ack']);
                }
            }
        }
    }

    private function feed(int $lane): void
    {
        if ($this->busy[$lane] || $this->queues[$lane] === []) {
            return;
        }
        $task = array_shift($this->queues[$lane]);
        $this->busy[$lane] = true;
        self::send($this->sockets[$lane], ['kind' => 'task'] + $task);
    }

    /**
     * A lane's whole life: one task after the other until the parent's end closes.
     *
     * @param resource $socket
     */
    private static function serve($socket, \Closure $work): never
    {
        $buffer = '';
        // an idle lane waits as long as it takes: only a closed socket ends it
        stream_set_timeout($socket, 86_400);
        $next = static function () use ($socket, &$buffer): ?array {
            while (($message = self::take($buffer)) === null) {
                $chunk = fread($socket, 65536);
                if (($chunk === '' || $chunk === false) && feof($socket)) {
                    return null;
                }
                if ($chunk === false) {
                    continue;
                }
                $buffer .= $chunk;
            }

            return $message;
        };
        $tell = static function (array $message) use ($socket, $next): void {
            self::send($socket, $message);
            $next(); // the parent's ack: the message is on record before the lane goes on
        };
        try {
            while (($task = $next()) !== null) {
                $result = $work($task, $tell);
                self::send($socket, ['kind' => 'result', 'task' => $task, 'result' => $result]);
                Telemetry::exportIfDue();
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'CRITICAL lane ended: ' . $e->getMessage() . PHP_EOL);
        }
        // no shutdown functions or destructors of what the parent built: the parent sees the socket close
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    /**
     * @param resource $socket
     * @param array<string, mixed> $message
     */
    private static function send($socket, array $message): void
    {
        $bytes = serialize($message);
        $frame = pack('N', strlen($bytes)) . $bytes;
        for ($written = 0; $written < strlen($frame); $written += $n) {
            $n = fwrite($socket, substr($frame, $written));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('a lane socket closed');
            }
        }
    }

    /** @return array<string, mixed>|null the next whole message, cut from the buffer */
    private static function take(string &$buffer): ?array
    {
        if (strlen($buffer) < 4) {
            return null;
        }
        $length = (int) unpack('N', substr($buffer, 0, 4))[1];
        if (strlen($buffer) < 4 + $length) {
            return null;
        }
        $message = unserialize(substr($buffer, 4, $length));
        $buffer = substr($buffer, 4 + $length);

        return is_array($message) ? $message : [];
    }
}
