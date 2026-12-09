<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Subscription\Feed;
use App\Shared\Subscription\FailureKind;
use App\Shared\Subscription\StoreFailure;
use App\Shared\Subscription\TlsHandshake;

/**
 * One call of the EventSourcingDB HTTP API, read as it arrives. It fails with what cURL and the status say about it:
 * a broken transport, 429 and 5xx are an outage, a refused token is a wrong setup, TLS and anything else counts.
 */
final class Exchange
{
    /** Replies that break HTTP: no retry gets past them. */
    private const COUNTED = [1, 3, 8, 16, 61, 92, 95];

    private ?\CurlHandle $handle;
    private string $body = '';
    private string $line = '';
    private bool $settled = false;
    private bool $oneDocument = false;
    private ?StoreFailure $failure = null;
    /** @var list<string> */
    private array $lines = [];
    private int $held = 0;
    private bool $ended = false;
    private float $heard;

    /**
     * @param array<string, mixed> $request
     * @param bool $whole whether the whole answer comes within $stallMs, heartbeats or not
     */
    public function __construct(private readonly \CurlMultiHandle $multi, string $url, string $token, string $method, string $path, array $request, private readonly int $stallMs, private readonly bool $whole = false)
    {
        $body = json_encode((object) $request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $handle = curl_init(rtrim($url, '/') . $path);
        if ($handle === false) {
            throw new \RuntimeException('no cURL handle');
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Expect:', 'Authorization: Bearer ' . $token, 'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT_MS => $stallMs,
            // a store that comes back may have another address
            CURLOPT_DNS_CACHE_TIMEOUT => 0,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => function (\CurlHandle $_, string $chunk): int {
                $this->heard = $this->whole ? $this->heard : microtime(true);
                $this->take($chunk);

                return strlen($chunk);
            },
        ] + ($method === 'POST' ? self::once($body) : [CURLOPT_POSTFIELDS => $body]));
        $this->handle = $handle;
        $this->heard = microtime(true);
        curl_multi_add_handle($multi, $handle);
        curl_multi_exec($multi, $running);
    }

    /**
     * cURL sends a call again by itself when a used connection ends before the answer, but it cannot rewind a body it
     * reads from here: the store may have taken the write.
     *
     * @return array<int, mixed>
     */
    private static function once(string $body): array
    {
        $at = 0;

        return [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILESIZE => strlen($body),
            CURLOPT_READFUNCTION => static function (\CurlHandle $_, mixed $file, int $length) use ($body, &$at): string {
                $part = substr($body, $at, $length);
                $at += strlen($part);

                return $part;
            },
        ];
    }

    /** Takes what has arrived, at most about $max lines, and waits up to $seconds for the first. */
    public function pump(float $seconds, int $max = PHP_INT_MAX): void
    {
        $until = microtime(true) + $seconds;
        while (!$this->ended) {
            curl_multi_exec($this->multi, $running);
            $this->ended = $running === 0;
            $left = $until - microtime(true);
            if ($this->ended || count($this->lines) >= $max || $this->held >= Feed::PAGE_BYTES) {
                break;
            }
            if (($this->whole || $this->lines === []) && microtime(true) - $this->heard > $this->stallMs / 1000) {
                throw StoreFailure::unreachable(sprintf($this->whole ? 'EventSourcingDB gave no whole answer in %d ms' : 'EventSourcingDB sent nothing for %d ms', $this->stallMs), 'timeout');
            }
            if ($this->lines !== []) {
                if (curl_multi_select($this->multi, 0.0) <= 0) {
                    break;
                }
                continue;
            }
            if ($left <= 0) {
                break;
            }
            if (curl_multi_select($this->multi, min($left, 0.25)) === -1) {
                usleep(1000);
            }
        }
        if ($this->ended && !$this->settled) {
            $this->settled = true;
            try {
                $this->settle();
            } catch (StoreFailure $e) {
                $this->failure = $e;
            }
        }
        // what came before the break is handed over first
        if ($this->failure !== null && $this->lines === []) {
            throw $this->failure;
        }
    }

    /** @return list<string> the whole lines that have arrived, at most $max and up to the one that reaches $bytes */
    public function lines(int $max = PHP_INT_MAX, int $bytes = PHP_INT_MAX): array
    {
        $count = $size = 0;
        while ($count < min($max, count($this->lines)) && $size < $bytes) {
            $size += strlen($this->lines[$count++]);
        }
        $this->held -= $size;

        return array_splice($this->lines, 0, $count);
    }

    public function hasEnded(): bool
    {
        return $this->ended && $this->lines === [] && $this->failure === null;
    }

    /** The rest of the answer: for a call that answers one document. */
    public function text(): string
    {
        $this->oneDocument = true;
        while (!$this->ended) {
            $this->pump(1.0);
            $this->lines();
        }
        $this->pump(0.0);

        return $this->body;
    }

    /** @return int the status of the answer, 0 before there is one */
    public function status(): int
    {
        return $this->handle === null ? 0 : (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE);
    }

    /** @return bool whether the connection can serve the next call */
    public function close(): bool
    {
        if ($this->handle !== null) {
            curl_multi_remove_handle($this->multi, $this->handle);
        }
        $this->handle = null;

        return $this->ended;
    }

    private function take(string $chunk): void
    {
        if ($this->handle !== null && $this->status() !== 200) {
            $this->body .= $chunk;

            return;
        }
        $this->body = strlen($this->body) < 4096 ? $this->body . $chunk : $this->body;
        $parts = explode("\n", $chunk);
        $rest = (string) array_pop($parts);
        foreach ($parts as $part) {
            $this->hand($this->line . $part);
            $this->line = '';
        }
        $this->line .= $rest;
    }

    private function hand(string $line): void
    {
        if (trim($line) !== '') {
            $this->lines[] = $line;
            $this->held += strlen($line);
        }
    }

    private function settle(): void
    {
        if ($this->handle === null) {
            return;
        }
        $result = CURLE_OK;
        while (($info = curl_multi_info_read($this->multi)) !== false) {
            $result = $info['handle'] === $this->handle ? (int) $info['result'] : $result;
        }
        if ($result !== CURLE_OK) {
            throw self::broken($result, curl_error($this->handle) ?: (string) curl_strerror($result));
        }
        $status = $this->status();
        if ($status !== 200) {
            throw self::classify($status, trim($this->body));
        }
        if (!$this->oneDocument && trim($this->line) !== '') {
            if (!json_validate($this->line)) {
                throw StoreFailure::unreachable('EventSourcingDB ended its answer in the middle of a line', 'ended');
            }
            $this->hand($this->line);
            $this->line = '';
        }
    }

    private static function broken(int $code, string $text): StoreFailure
    {
        $counted = in_array($code, self::COUNTED, true) || TlsHandshake::refused($code, $text);
        $state = $code === CURLE_COULDNT_RESOLVE_HOST ? StoreFailure::UNRESOLVED : 'curl ' . $code;

        return new StoreFailure($counted ? FailureKind::Fatal : FailureKind::Transient, 'EventSourcingDB: ' . $text, $state);
    }

    private static function classify(int $status, string $body): StoreFailure
    {
        $kind = match (true) {
            $status === 401, $status === 403 => FailureKind::Misconfigured,
            $status === 429, $status >= 500 => FailureKind::Transient,
            default => FailureKind::Fatal,
        };

        return new StoreFailure($kind, 'EventSourcingDB answered ' . substr($body, 0, 2000), (string) $status);
    }
}
