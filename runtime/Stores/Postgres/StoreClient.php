<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\ConcurrencyViolation;
use App\Shared\SubjectNotPristine;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureKind;
use App\Shared\Subscription\StoreFailure;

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
        } catch (\Throwable $e) {
            $this->close();

            throw $e;
        }

        return $this->answer($deadlineMs + 1_000);
    }

    private function answer(int $waitMs): mixed
    {
        $socket = $this->socket();
        try {
            stream_set_timeout($socket, intdiv($waitMs, 1000), ($waitMs % 1000) * 1000);
            $length = unpack('N', self::read($socket, 4));
            // an empty object stays one: the data of an event may be empty
            $answer = Json::decode(self::read($socket, (int) ($length === false ? 0 : $length[1])));
        } catch (\Throwable $e) {
            $this->close();

            throw $e;
        }
        if (is_array($answer) && array_key_exists('ok', $answer)) {
            return $answer['ok'];
        }

        throw self::failure(is_array($answer) ? (array) ($answer['error'] ?? []) : []);
    }

    /**
     * Sends a call now and reads its answer later, bounded from now, on a connection of its own.
     *
     * @param list<mixed> $args
     * @return \Closure(): mixed
     */
    public static function start(string $path, string $op, array $args, int $deadlineMs): \Closure
    {
        $until = microtime(true) + $deadlineMs / 1000;
        $client = new self($path);
        $frame = json_encode([$op, $args], JSON_THROW_ON_ERROR);
        self::write($client->socket(), pack('N', strlen($frame)) . $frame);

        return static function () use ($client, $until): mixed {
            try {
                return $client->answer(max(1, (int) round(($until - microtime(true)) * 1000)));
            } finally {
                $client->close();
            }
        };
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
            default => new StoreFailure(FailureKind::tryFrom((string) ($error['kind'] ?? '')) ?? FailureKind::Fatal, $message, (string) ($error['state'] ?? '')),
        };
    }

    /**
     * What a client reads back of a failure in the server.
     *
     * @return array{kind: string, message: string, subject?: string, state?: string}
     */
    public static function described(\Throwable $e): array
    {
        return match (true) {
            $e instanceof ConcurrencyViolation => ['kind' => 'conflict', 'message' => $e->getMessage(), 'subject' => $e->subject],
            $e instanceof SubjectNotPristine => ['kind' => 'pristine', 'message' => $e->getMessage(), 'subject' => $e->subject],
            $e instanceof StoreFailure => ['kind' => $e->kind->value, 'message' => $e->getMessage(), 'state' => $e->state],
            default => ['kind' => Failure::reading($e)[0]->value, 'message' => Failure::reading($e)[1]],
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
            throw StoreFailure::unreachable(sprintf('the event store server at %s does not answer: %s', $this->path, $reason), '08001');
        }

        return $this->socket = $socket;
    }

    /** @param resource $socket */
    private static function write($socket, string $bytes): void
    {
        while ($bytes !== '') {
            $written = @fwrite($socket, $bytes);
            if ($written === false || $written === 0) {
                throw StoreFailure::unreachable('the event store server closed the connection', '08006');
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
                throw SqlFailure::timeout('the event store server gave no answer in time');
            }
            if ($chunk === false || ($chunk === '' && feof($socket))) {
                throw StoreFailure::unreachable('the event store server closed the connection', '08006');
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
