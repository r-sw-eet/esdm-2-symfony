<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Subscription\TransientFailure;

/**
 * An EventSourcingDB observe stream read in bursts: take() hands over every event that has arrived,
 * so a consumer that fell behind handles them in one pass instead of one round trip each.
 */
final class EventStream
{
    /** Without an event or a heartbeat for this long, the connection counts as dead. */
    private const STALL_SECONDS = StoreConnection::STALL_MS / 1000;

    private ?\CurlMultiHandle $multi = null;
    private ?\CurlHandle $handle = null;
    private string $buffer = '';
    /** @var list<array<string, mixed>> */
    private array $arrived = [];
    private ?\RuntimeException $failure = null;
    private float $heard = 0.0;

    public function __construct(private readonly string $url, private readonly string $apiToken)
    {
    }

    /** Observes a subject and everything under it, after the given event id (-1 for the start). */
    public function observe(string $subject, int $after): void
    {
        $this->close();
        $options = ['recursive' => true];
        if ($after >= 0) {
            $options['lowerBound'] = ['id' => (string) $after, 'type' => 'exclusive'];
        }
        $handle = curl_init(rtrim($this->url, '/') . '/api/v1/observe-events');
        if ($handle === false) {
            throw new \RuntimeException('Observe stream: no cURL handle');
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Expect:', 'Authorization: Bearer ' . $this->apiToken, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => (string) json_encode(['subject' => $subject, 'options' => $options]),
            CURLOPT_CONNECTTIMEOUT => (int) self::STALL_SECONDS,
            CURLOPT_WRITEFUNCTION => function (\CurlHandle $handle, string $chunk): int {
                $this->heard = microtime(true);
                $this->buffer .= $chunk;
                if ((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200) {
                    $this->parse();
                }

                return strlen($chunk);
            },
        ]);
        $this->multi = curl_multi_init();
        curl_multi_add_handle($this->multi, $handle);
        $this->handle = $handle;
        $this->heard = microtime(true);
    }

    /**
     * The events that have arrived, oldest first, at most $max of them. With none, it waits up to
     * $waitMs for the first; a stream that ended or stalled throws once its events are handed over,
     * a TransientFailure when the connection was lost and another RuntimeException when the store refused.
     *
     * @return list<array<string, mixed>> CloudEvents as the store sends them
     */
    public function take(int $max, int $waitMs): array
    {
        $deadline = microtime(true) + $waitMs / 1000;
        while (true) {
            $this->pump($max);
            if ($this->arrived !== []) {
                return array_splice($this->arrived, 0, $max);
            }
            if ($this->failure !== null) {
                $failure = $this->failure;
                $this->close();

                throw $failure;
            }
            if (microtime(true) - $this->heard > self::STALL_SECONDS) {
                $this->close();

                throw new TransientFailure(sprintf('No event and no heartbeat arrived for %d seconds', (int) self::STALL_SECONDS));
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return [];
            }
            if (curl_multi_select($this->multi, min($left, 1.0)) === -1) {
                usleep(1000); // nothing to wait on yet, as while the connection is being set up
            }
        }
    }

    public function close(): void
    {
        if ($this->multi !== null && $this->handle !== null) {
            curl_multi_remove_handle($this->multi, $this->handle);
            curl_multi_close($this->multi);
        }
        $this->multi = null;
        $this->handle = null;
        $this->buffer = '';
        $this->arrived = [];
        $this->failure = null;
    }

    /** Reads what the socket holds right now; beyond $max events the rest waits there, unread. */
    private function pump(int $max): void
    {
        if ($this->multi === null || $this->handle === null) {
            $this->failure ??= new \RuntimeException('Observe stream is not open');

            return;
        }
        if ($this->failure !== null) {
            return;
        }
        $running = 1;
        while (count($this->arrived) < $max) {
            $status = curl_multi_exec($this->multi, $running);
            if ($status !== CURLM_OK) {
                $this->failure = new TransientFailure('Observe stream failed: ' . curl_multi_strerror($status));

                return;
            }
            if ($running === 0 || $this->failure !== null || curl_multi_select($this->multi, 0.0) <= 0) {
                break;
            }
        }
        if ($this->failure !== null) {
            return;
        }
        if ($running === 0) {
            $code = (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE);
            $result = (int) (curl_multi_info_read($this->multi)['result'] ?? CURLE_OK);
            // a lost connection or a stream the store closed is the network's failure; another status is the store's answer
            $message = $result !== CURLE_OK ? 'Observe stream failed: ' . curl_strerror($result) : sprintf('Observe stream ended (%d%s)', $code, $code === 200 ? '' : ' ' . trim($this->buffer));
            // a broken transport, or a store that ends the stream, restarts or answers 5xx, is away for now; TLS, a broken reply or a 4xx counts
            $away = $result !== CURLE_OK ? StoreConnection::transportOutage($result) : $code === 200 || $code >= 500 || $code === 429;
            $this->failure = $away ? new TransientFailure($message, $code) : new \RuntimeException($message, $code);
        }
    }

    /** Whole lines only: the rest of the buffer is a line still arriving. */
    private function parse(): void
    {
        $lines = explode("\n", $this->buffer);
        $this->buffer = (string) array_pop($lines);
        foreach ($lines as $line) {
            if (trim($line) === '' || $this->failure !== null) {
                continue;
            }
            $item = json_decode($line, true);
            $type = is_array($item) ? ($item['type'] ?? null) : null;
            if ($type === 'event' && is_array($item['payload'] ?? null)) {
                $this->arrived[] = $item['payload'];
            } elseif ($type === 'error') {
                // the store ended the stream (a shutdown, an overload): a read from the cursor gets past it, as nimbus's unreachable
                $error = (string) ($item['payload']['error'] ?? 'unknown error');
                $this->failure = new TransientFailure('Observe stream ended by the store: ' . $error);
            } elseif ($type !== 'heartbeat') {
                $this->failure = new \RuntimeException('Observe stream: unreadable line');
            }
        }
    }
}
