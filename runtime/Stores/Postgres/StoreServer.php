<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Revolt\EventLoop;

use function Amp\async;

/**
 * One per container: the store calls of every process of the role (HTTP threads, lanes, process manager
 * slots) share its CONNECTIONS and its append queue, as the threads of one process share a pool elsewhere.
 * A call is one length-prefixed JSON frame [op, args]; the answer is {ok} or {error}.
 */
final class StoreServer
{
    /** The family's command pool: at most this many store calls of the container at once. */
    public const CONNECTIONS = 10;

    private const BACKLOG = 1024;

    private readonly AppendQueue $queue;

    public function __construct(private readonly EventStore $store)
    {
        $this->queue = new AppendQueue($store);
    }

    /** Listens on the socket until the process ends. */
    public static function serve(string $path, EventStore $local): void
    {
        $server = new self($local->servedOn(new PooledSql($local->url(), self::CONNECTIONS)));
        @unlink($path);
        // every HTTP thread, lane and slot may connect at once
        $context = stream_context_create(['socket' => ['backlog' => self::BACKLOG]]);
        $listener = @stream_socket_server('unix://' . $path, $code, $reason, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($listener === false) {
            throw new \RuntimeException(sprintf('the event store server cannot listen on %s: %s', $path, $reason));
        }
        EventLoop::onReadable($listener, static function (string $_watcher, $listener) use ($server): void {
            while (($client = @stream_socket_accept($listener, 0)) !== false) {
                $server->accept($client);
            }
        });
        EventLoop::run();
    }

    /** @param resource $client */
    private function accept($client): void
    {
        $buffer = '';
        EventLoop::onReadable($client, function (string $watcher, $client) use (&$buffer): void {
            $data = @fread($client, 65536);
            if ($data === false || ($data === '' && feof($client))) {
                EventLoop::cancel($watcher);
                fclose($client);

                return;
            }
            $buffer .= $data;
            while (strlen($buffer) >= 4) {
                $length = (int) unpack('N', substr($buffer, 0, 4))[1];
                if (strlen($buffer) < 4 + $length) {
                    break;
                }
                $frame = substr($buffer, 4, $length);
                $buffer = substr($buffer, 4 + $length);
                async(function () use ($frame, $client): void {
                    $answer = json_encode($this->answer($frame), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                    $bytes = pack('N', strlen($answer)) . $answer;
                    while ($bytes !== '' && is_resource($client)) {
                        $written = @fwrite($client, $bytes);
                        if ($written === false || $written === 0) {
                            return;
                        }
                        $bytes = substr($bytes, $written);
                    }
                })->ignore();
            }
        });
    }

    /** @return array{ok: mixed}|array{error: array<string, string>} */
    private function answer(string $frame): array
    {
        try {
            [$op, $args] = json_decode($frame, true, 512, JSON_THROW_ON_ERROR);
            if ($op === 'append' && ($args[4] ?? []) === []) {
                EventStore::raise($this->queue->append($this->store->item(...$args)));

                return ['ok' => null];
            }

            return ['ok' => $this->store->answer((string) $op, (array) $args)];
        } catch (\Throwable $e) {
            return ['error' => StoreClient::described($e)];
        }
    }
}
