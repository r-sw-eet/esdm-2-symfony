<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Subscription\TransientFailure;
use Thenativeweb\Eventsourcingdb\Client;

/**
 * Where EventSourcingDB answers, and with which token. The SDK allows one request in flight per
 * client, so each user gets a client of its own.
 */
final class StoreConnection
{
    /** Every call (append, reads, the feed) without a byte for this long fails unreachable: the family's stall bound. */
    public const STALL_MS = 10_000;

    private ?\CurlMultiHandle $multi = null;

    public function __construct(
        private readonly string $url,
        private readonly string $apiToken,
    ) {
    }

    /** cURL's TLS setup failures and replies that break HTTP: no retry gets past them. Every other transport failure, a TLS shutdown included, is an outage. */
    private const COUNTED_CURL_CODES = [1, 3, 8, 16, 35, 53, 54, 58, 59, 60, 61, 64, 66, 77, 82, 83, 90, 91, 92, 95];

    /** A failed transfer by what failed: true when the transport broke (refused, reset, closed, cut short), false for TLS or protocol. */
    public static function transportOutage(int $curlCode): bool
    {
        return $curlCode !== 0 && !in_array($curlCode, self::COUNTED_CURL_CODES, true);
    }

    public function client(): Client
    {
        return new Client($this->url, $this->apiToken, self::STALL_MS / 1000);
    }

    /** The answer to verify-api-token every EventSourcingDB SDK reads: the store is known by it, never by a header. */
    public const TOKEN_VERIFIED = 'io.eventsourcingdb.api.api-token-verified';

    /**
     * The probe (D4): the token answer within the stall bound. A refused token, or an answer that is
     * not the store's, is a configuration error; silence, 429 and 5xx are an outage.
     */
    public function verify(): void
    {
        $failure = ($this->startVerify(self::STALL_MS))();
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Whether the store gives its token answer within the deadline, for /health. */
    public function answers(int $deadlineMs): bool
    {
        return ($this->startAnswer($deadlineMs))();
    }

    /**
     * The same call, sent now and judged later, so it runs beside the read store's probe.
     *
     * @return \Closure(): bool
     */
    public function startAnswer(int $deadlineMs): \Closure
    {
        $verify = $this->startVerify($deadlineMs);

        return static fn (): bool => $verify() === null;
    }

    /** @return \Closure(): ?\RuntimeException null when the store gave its token answer */
    private function startVerify(int $deadlineMs): \Closure
    {
        $url = rtrim($this->url, '/');
        $curl = curl_init($url . '/api/v1/verify-api-token');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '{}',
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->apiToken, 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => $deadlineMs,
            CURLOPT_TIMEOUT_MS => $deadlineMs,
            CURLOPT_NOSIGNAL => true,
        ]);
        // one multi handle per process keeps the connection, so the request is on the wire before this returns
        $multi = $this->multi ??= curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        curl_multi_exec($multi, $running);

        return static function () use ($multi, $curl, $url, $deadlineMs): ?\RuntimeException {
            do {
                $status = curl_multi_exec($multi, $running);
                if ($running > 0 && $status === CURLM_OK) {
                    curl_multi_select($multi, 0.1);
                }
            } while ($running > 0 && $status === CURLM_OK);
            $result = CURLE_OPERATION_TIMEDOUT;
            while (($info = curl_multi_info_read($multi)) !== false) {
                if ($info['handle'] === $curl) {
                    $result = $info['result'];
                }
            }
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $body = (string) curl_multi_getcontent($curl);
            curl_multi_remove_handle($multi, $curl);

            return match (true) {
                $result === CURLE_COULDNT_RESOLVE_HOST => new \RuntimeException(sprintf('EventSourcingDB could not resolve host %s', (string) parse_url($url, PHP_URL_HOST))),
                $result === CURLE_OPERATION_TIMEDOUT => new TransientFailure(sprintf('EventSourcingDB sent nothing for %d ms', $deadlineMs)),
                $result !== CURLE_OK && self::transportOutage($result) => new TransientFailure('EventSourcingDB connection failed: ' . curl_strerror($result)),
                $result !== CURLE_OK => new \RuntimeException('EventSourcingDB connection failed: ' . curl_strerror($result), $result),
                in_array($code, [401, 403], true) => new \RuntimeException(sprintf('EventSourcingDB refused the API token (HTTP %d)', $code), $code),
                $code === 429 || $code >= 500 => new TransientFailure(sprintf('EventSourcingDB is out of reach for now (HTTP %d)', $code), $code),
                $code < 200 || $code >= 300 => new \RuntimeException(sprintf('EventSourcingDB refused the token check (HTTP %d)', $code), $code),
                (json_decode($body, true)['type'] ?? null) !== self::TOKEN_VERIFIED => new \RuntimeException(sprintf('%s is not an EventSourcingDB: %s', $url, substr($body, 0, 200))),
                default => null,
            };
        };
    }

    public function stream(): EventStream
    {
        return new EventStream($this->url, $this->apiToken);
    }
}
