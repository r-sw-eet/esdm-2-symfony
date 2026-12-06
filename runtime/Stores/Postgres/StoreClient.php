<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\ConcurrencyViolation;
use App\Shared\SubjectNotPristine;

/**
 * One process's line to the container's store server: a call and its answer as length-prefixed JSON. The
 * answer waits at most the call's deadline plus a second; a server that is gone reads as a lost connection.
 */
final class StoreClient
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(private readonly string $path)
    {
    }

    /** @param list<mixed> $args */
    public function call(string $op, array $args, int $deadlineMs): mixed
    {
        $frame = json_encode([$op, $args], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
        $socket = $this->socket();
        try {
            self::write($socket, pack('N', strlen($frame)) . $frame);
            stream_set_timeout($socket, intdiv($deadlineMs, 1000) + 1, ($deadlineMs % 1000) * 1000);
            $length = unpack('N', self::read($socket, 4));
            $answer = json_decode(self::read($socket, (int) ($length === false ? 0 : $length[1])), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->close();

            throw $e;
        }
        if (is_array($answer) && array_key_exists('ok', $answer)) {
            return $answer['ok'];
        }

        throw self::failure(is_array($answer) ? (array) ($answer['error'] ?? []) : []);
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }

    /**
     * The error the server met, as the classes this process's callers judge.
     *
     * @param array<mixed> $error
     */
    public static function failure(array $error): \Throwable
    {
        $message = (string) ($error['message'] ?? 'the event store server failed');

        return match ($error['kind'] ?? null) {
            'conflict' => new ConcurrencyViolation((string) ($error['subject'] ?? '')),
            'pristine' => new SubjectNotPristine((string) ($error['subject'] ?? '')),
            'timeout' => new ReadTimeout($message),
            'sql' => new \PDOException($message),
            default => new \RuntimeException($message),
        };
    }

    /**
     * What a client reads back of a failure in the server.
     *
     * @return array{kind: string, message: string, subject?: string}
     */
    public static function described(\Throwable $e): array
    {
        return match (true) {
            $e instanceof ConcurrencyViolation => ['kind' => 'conflict', 'message' => $e->getMessage(), 'subject' => $e->subject],
            $e instanceof SubjectNotPristine => ['kind' => 'pristine', 'message' => $e->getMessage(), 'subject' => $e->subject],
            $e instanceof ReadTimeout => ['kind' => 'timeout', 'message' => $e->getMessage()],
            $e instanceof \PDOException => ['kind' => 'sql', 'message' => $e->getMessage()],
            // the class stays in the text, so the classifier reads a lost connection as one
            default => ['kind' => 'error', 'message' => $e::class . ': ' . $e->getMessage()],
        };
    }

    /** @return resource */
    private function socket()
    {
        if (is_resource($this->socket)) {
            return $this->socket;
        }
        $socket = @stream_socket_client('unix://' . $this->path, $code, $reason, StoreConnection::PG_CONNECT_TIMEOUT_MS / 1000);
        if ($socket === false) {
            throw new \PDOException(sprintf('SQLSTATE[08001]: the event store server at %s does not answer: %s', $this->path, $reason));
        }

        return $this->socket = $socket;
    }

    /** @param resource $socket */
    private static function write($socket, string $bytes): void
    {
        while ($bytes !== '') {
            $written = @fwrite($socket, $bytes);
            if ($written === false || $written === 0) {
                throw new \PDOException('SQLSTATE[08006]: the event store server closed the connection');
            }
            $bytes = substr($bytes, $written);
        }
    }

    /** @param resource $socket */
    private static function read($socket, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $chunk = @fread($socket, $length - strlen($bytes));
            if (stream_get_meta_data($socket)['timed_out']) {
                throw new ReadTimeout('the event store server gave no answer in time');
            }
            if ($chunk === false || ($chunk === '' && feof($socket))) {
                throw new \PDOException('SQLSTATE[08006]: the event store server closed the connection');
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
