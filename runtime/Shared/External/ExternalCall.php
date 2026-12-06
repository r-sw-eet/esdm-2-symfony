<?php

declare(strict_types=1);

namespace App\Shared\External;

use App\Shared\Subscription\Causation;
use App\Shared\Subscription\TransientFailure;

/** One outbound HTTP call with its auth, its retry, and one structured log line per attempt (0010 §2). */
final class ExternalCall
{
    /** The pause before a failed effect gets its second round (0010). */
    public const ROUND_PAUSE_MS = 1000;

    /** The whole of one outbound request, answer included, as in the family. */
    public const OUTBOUND_TIMEOUT_MS = 10_000;

    public const HANDLER_ROUNDS = 2;

    /** The idempotency key of the call under way: the causation id of its delivery and its index. */
    private static ?string $key = null;

    /** @var array{0: string, 1: string}|null the handler subscription and event of the delivery under way */
    private static ?array $delivery = null;

    /** The idempotency key the call under way carries. */
    public static function key(): ?string
    {
        return self::$key;
    }

    /**
     * Runs a delivery whose calls each carry `Idempotency-Key` = causation id of ($reactor, $eventId, index),
     * so a call made again is recognisable.
     *
     * @template T
     * @param \Closure(): T $delivery
     * @return T
     */
    public static function during(string $reactor, string $eventId, \Closure $delivery): mixed
    {
        [$outerKey, $outer] = [self::$key, self::$delivery];
        self::$delivery = [$reactor, $eventId];
        self::$key = Causation::causationId($reactor, $eventId, 0);
        try {
            return $delivery();
        } finally {
            [self::$key, self::$delivery] = [$outerKey, $outer];
        }
    }

    /**
     * One run of a handler's side effects (0010): each in order, each up to HANDLER_ROUNDS rounds before the next.
     * An unwired call is passed over; a provider that never answered is transient (1002 section 16).
     *
     * @param list<\Closure(): mixed> $effects
     */
    public static function runEffects(array $effects, string $handler = ''): void
    {
        foreach ($effects as $index => $effect) {
            if (self::$delivery !== null) {
                self::$key = Causation::causationId(self::$delivery[0], self::$delivery[1], $index);
            }
            for ($round = 1; $round <= self::HANDLER_ROUNDS; $round++) {
                try {
                    $effect();
                    break;
                } catch (NotWired $e) {
                    self::log(['handler' => $handler, 'error' => $e->getMessage()]);
                    break;
                } catch (CallFailed $e) {
                    self::log(['handler' => $handler, 'round' => $round, 'of' => self::HANDLER_ROUNDS, 'error' => $e->getMessage()]);
                    if ($round === self::HANDLER_ROUNDS) {
                        throw $e;
                    }
                    usleep(self::ROUND_PAUSE_MS * 1000);
                }
            }
        }
    }

    /**
     * @param array{kind?: string, env?: string, header?: string} $auth
     * @param array<string, mixed> $body
     */
    public static function send(string $system, string $capability, string $method, string $url, array $body, array $auth, int $times, float $backoff): int
    {
        $times = max($times, 1);
        $last = '';
        $status = 0;
        $answered = false;
        for ($attempt = 1; $attempt <= $times; $attempt++) {
            $context = stream_context_create(['http' => [
                'method' => $method,
                'header' => implode("\r\n", self::headers($auth)),
                'content' => (string) json_encode($body),
                'timeout' => self::OUTBOUND_TIMEOUT_MS / 1000,
                'ignore_errors' => true,
            ]]);
            $deadline = microtime(true) + self::OUTBOUND_TIMEOUT_MS / 1000;
            error_clear_last();
            $stream = @fopen($url, 'r', false, $context);
            $why = $stream === false ? (string) (error_get_last()['message'] ?? 'no answer') : '';
            $answer = $stream === false ? false : self::readUntil($stream, $deadline);
            if ($stream !== false && $answer === false) {
                $why = 'no answer within ' . self::OUTBOUND_TIMEOUT_MS . ' ms';
            }
            $headers = $stream === false ? [] : (array) (stream_get_meta_data($stream)['wrapper_data'] ?? []);
            if ($stream !== false) {
                fclose($stream);
            }
            $status = 0;
            foreach ($headers as $header) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
            $answered = $answered || $answer !== false;
            $last = $answer === false ? 'no answer from ' . $url . ($why === '' ? '' : ' (' . $why . ')') : 'HTTP ' . $status;
            self::log(['externalCall' => $system . '.' . $capability, 'attempt' => $attempt, 'status' => $status]);
            if ($status >= 200 && $status < 300) {
                return $status;
            }
            if ($attempt < $times) {
                usleep((int) ($backoff * $attempt * 1_000_000));
            }
        }

        $failure = sprintf('%s.%s failed after %d attempt(s): %s', $system, $capability, $times, $last);

        // no answer at all is an outage of the provider, which a later run gets past
        throw new CallFailed($failure, $status, $answered ? null : new TransientFailure($failure));
    }

    /**
     * The answer, or false when it is not complete by the deadline: the stream timeout alone only bounds the pause between bytes.
     *
     * @param resource $stream
     */
    private static function readUntil($stream, float $deadline): string|false
    {
        $answer = '';
        while (!feof($stream)) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return false;
            }
            stream_set_timeout($stream, (int) $left, (int) (($left - (int) $left) * 1_000_000));
            $chunk = fread($stream, 8192);
            if ($chunk === false) {
                return false;
            }
            $answer .= $chunk;
        }

        return $answer;
    }

    /** `${NAME}` takes the env var; `<SYSTEM>_BASE_URL` overrides a literal base url. */
    public static function baseUrl(string $system, string $declared): string
    {
        if (preg_match('/^\$\{([A-Z0-9_]+)\}$/', $declared, $m) === 1) {
            return rtrim((string) getenv($m[1]), '/');
        }
        $override = getenv(strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '_', $system)) . '_BASE_URL');

        return rtrim(is_string($override) && $override !== '' ? $override : $declared, '/');
    }

    /** @param array<string, mixed> $line */
    public static function log(array $line): void
    {
        file_put_contents('php://stderr', json_encode($line) . "\n");
    }

    /**
     * @param array{kind?: string, env?: string, header?: string} $auth
     * @return list<string>
     */
    private static function headers(array $auth): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (self::$key !== null) {
            $headers[] = 'Idempotency-Key: ' . self::$key;
        }
        $kind = $auth['kind'] ?? null;
        if ($kind === null) {
            return $headers;
        }
        $secret = (string) getenv((string) ($auth['env'] ?? ''));
        if ($secret === '') {
            self::log(['externalCall' => 'auth', 'warning' => ($auth['env'] ?? '') . ' is not set, sending without credentials']);
        }

        return [...$headers, ...match ($kind) {
            'bearer' => ['Authorization: Bearer ' . $secret],
            'basic' => ['Authorization: Basic ' . base64_encode($secret)],
            'header' => [($auth['header'] ?? 'X-Api-Key') . ': ' . $secret],
            default => [],
        }];
    }
}
