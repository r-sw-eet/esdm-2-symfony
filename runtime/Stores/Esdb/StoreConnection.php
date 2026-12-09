<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Subscription\FailureKind;
use App\Shared\Subscription\StoreFailure;

/** Where EventSourcingDB answers, with which token, and the connections to it that are free for the next call. */
final class StoreConnection
{
    /** A read or the feed without a byte for this long fails unreachable, a write or a probe without its whole answer. */
    public const STALL_MS = 10_000;

    /** The answer to verify-token every EventSourcingDB SDK reads: the store is known by it, never by a header. */
    public const TOKEN_VERIFIED = 'io.eventsourcingdb.api.token-verified';

    /** The error code of a lost race. */
    public const PRECONDITION_VIOLATED = 'precondition-violated';

    /** Error codes of a store that may take the same call later. */
    private const TRANSIENT = [self::PRECONDITION_VIOLATED, 'server-shutting-down', 'store-read-only', 'disk-full', 'restore-in-progress', 'store-failed', 'indexes-rebuilding'];

    private const MISCONFIGURED = ['license-invalid', 'capacity-exceeded'];

    /** @var list<\CurlMultiHandle> */
    private array $free = [];

    public function __construct(private readonly string $url, private readonly string $apiToken)
    {
    }

    /**
     * A refused write is an answer 200 too, so it is done only when the answer came to its end without an error.
     *
     * @param array<string, mixed> $request
     */
    public function write(string $path, array $request): void
    {
        // the stored events are counted, not parsed: nobody needs them
        iterator_count($this->answer('POST', $path, $request));
    }

    /**
     * The data of a call that answers one JSON line each; the connection goes when the reader stops early.
     *
     * @param array<string, mixed> $request
     * @return \Generator<int, array<string, mixed>>
     */
    public function read(string $path, array $request, string $type): \Generator
    {
        foreach ($this->answer('QUERY', $path, $request) as $line) {
            $data = self::data($line, $type);
            if ($data !== null) {
                yield $data;
            }
        }
    }

    /** @return array<string, mixed>|null the data of a line of the wanted type, null for a heartbeat and the end */
    public static function data(string $line, string $type): ?array
    {
        try {
            $item = Json::decode($line);
        } catch (\JsonException) {
            $item = null;
        }
        $kind = is_array($item) ? ($item['type'] ?? null) : null;
        if ($kind === 'heartbeat' || $kind === 'end') {
            return null;
        }
        $data = is_array($item) ? ($item['data'] ?? null) : null;
        if ($kind === 'error') {
            throw self::refusal(is_array($data) ? $data : []);
        }
        if ($type === 'row' && is_array($data)) {
            $data = $data['value'] ?? null;
        }
        if ($kind !== $type || !is_array($data)) {
            throw StoreFailure::refused('EventSourcingDB sent a line that cannot be read');
        }

        return $data + ['bytes' => strlen($line)];
    }

    /**
     * The lines of a finite answer before the one that settles it. The rest is read too, so the connection can serve
     * the next call.
     *
     * @param array<string, mixed> $request
     * @return \Generator<int, string>
     */
    private function answer(string $method, string $path, array $request): \Generator
    {
        $exchange = $this->open($method, $path, $request, self::STALL_MS, $multi);
        $last = null;
        try {
            while (!$exchange->hasEnded()) {
                try {
                    $exchange->pump(1.0, 1000);
                } catch (StoreFailure $e) {
                    // a connection that breaks after the last line changes nothing
                    if ($last !== null) {
                        break;
                    }
                    throw $e;
                }
                foreach ($exchange->lines() as $line) {
                    if ($last !== null) {
                        continue;
                    }
                    if (self::settles($line)) {
                        $last = $line;
                    } else {
                        yield $line;
                    }
                }
            }
        } finally {
            $this->release($exchange, $multi);
        }
        if ($last === null) {
            throw StoreFailure::unreachable('EventSourcingDB ended its answer before the end', 'ended');
        }
        self::data($last, 'end');
    }

    /** Whether the line is the `end` or an `error`; an event or a row is known by how it begins and not parsed here. */
    private static function settles(string $line): bool
    {
        if (str_starts_with($line, '{"type":"event"') || str_starts_with($line, '{"type":"row"')) {
            return false;
        }

        return in_array(json_decode($line, true)['type'] ?? null, ['end', 'error'], true);
    }

    /** @param array<string, mixed> $error judged by the last part of its code, never by its text */
    private static function refusal(array $error): StoreFailure
    {
        $code = substr((string) strrchr('/' . self::text($error['code'] ?? null), '/'), 1);
        $kind = match (true) {
            in_array($code, self::TRANSIENT, true) => FailureKind::Transient,
            in_array($code, self::MISCONFIGURED, true) => FailureKind::Misconfigured,
            default => FailureKind::Fatal,
        };

        return new StoreFailure($kind, 'EventSourcingDB answered ' . substr($code . ': ' . self::text($error['description'] ?? null), 0, 2000), $code);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $request */
    public function observe(array $request): Exchange
    {
        return new Exchange(curl_multi_init(), $this->url, $this->apiToken, 'QUERY', '/api/v2/data/observe-events', $request, self::STALL_MS);
    }

    /** The probe (D4): a refused token, or an answer that is not the store's, is a wrong setup. */
    public function verify(): void
    {
        ($this->startVerify(self::STALL_MS))();
    }

    /**
     * The token check, sent now and judged later, so it runs beside the read store's probe.
     *
     * @return \Closure(): bool whether the store gave its token answer within the deadline
     */
    public function startAnswer(int $deadlineMs): \Closure
    {
        $verify = $this->startVerify($deadlineMs);

        return static function () use ($verify): bool {
            try {
                $verify();

                return true;
            } catch (StoreFailure) {
                return false;
            }
        };
    }

    /** @return \Closure(): void */
    private function startVerify(int $stallMs): \Closure
    {
        $exchange = $this->open('POST', '/api/v2/system/verify-token', [], $stallMs, $multi);

        return function () use ($exchange, $multi): void {
            try {
                $answer = $exchange->text();
            } finally {
                $this->release($exchange, $multi);
            }
            $item = json_decode($answer, true) ?? json_decode(explode("\n", $answer, 2)[0], true);
            if (($item['type'] ?? null) === 'error') {
                throw self::refusal(is_array($item['data'] ?? null) ? $item['data'] : []);
            }
            if (($item['data']['type'] ?? null) !== self::TOKEN_VERIFIED) {
                throw StoreFailure::misconfigured(sprintf('%s is not an EventSourcingDB: %s', $this->url, substr($answer, 0, 200)));
            }
        };
    }

    /**
     * @param array<string, mixed> $request
     * @param-out \CurlMultiHandle $multi
     */
    private function open(string $method, string $path, array $request, int $stallMs, ?\CurlMultiHandle &$multi): Exchange
    {
        $multi = array_pop($this->free) ?? curl_multi_init();

        return new Exchange($multi, $this->url, $this->apiToken, $method, $path, $request, $stallMs, whole: $method === 'POST');
    }

    private function release(Exchange $exchange, \CurlMultiHandle $multi): void
    {
        if ($exchange->close()) {
            $this->free[] = $multi;
        }
    }
}
