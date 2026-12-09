<?php

declare(strict_types=1);

namespace App\Shared\External;

use App\Shared\Subscription\Causation;
use App\Shared\EventStore\StoredEvent;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\Subscription;
use App\Shared\Subscription\TransientFailure;

/** One outbound HTTP call with its auth, its retry, and one structured log line per attempt (0010 §2). */
final class ExternalCall
{
    /** The pause before a failed effect gets its second round (0010). */
    public const ROUND_PAUSE_MS = 1000;

    /** The whole of one outbound request, answer included, as in the family. */
    public const OUTBOUND_TIMEOUT_MS = 10_000;

    public const HANDLER_ROUNDS = 2;

    /** The receiver is overloaded or being deployed: a later attempt gets past it, like one without an answer. */
    public const TRANSIENT_STATUSES = [429, 502, 503, 504];

    /** How much of an answer a log line holds when the wiring asks for it. */
    public const LOGGED_ANSWER_CHARS = 2000;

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
     * The handler as a subscription: one lane per source subject, so calls about one thing go out in order (1001 M16).
     *
     * @param \Closure(array<string, mixed>): StoredEvent $check
     */
    public static function subscription(HandlerDefinition $handler, \Closure $check): Subscription
    {
        $id = Failure::subscriptionId('handler', $handler->name());

        return new Subscription($id, '/', $handler->types(), $check, static fn (StoredEvent $event): string => $event->subject, static function (StoredEvent $event) use ($handler, $id): void {
            self::during($id, $event->id, static fn () => $handler->handle($event->payload));
        });
    }

    /**
     * One run of a handler's side effects (0010): each in order, each up to HANDLER_ROUNDS rounds before the next.
     * A provider that never answered is transient; an unwired call counts like any other failure (1002 section 16).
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
     * The request with its declared retry. Only an answer that arrived whole counts as delivered: a cut-off one is an
     * unknown outcome, and the same key keeps its retry safe.
     *
     * @param array{system: string, capability: string, method: string, path: string, base: string, env: string, auth: ?array{kind: string, env: string, header: string}, times: int, backoff: float, log: bool} $call
     * @param array<string, mixed> $params the values of the holes in the path
     * @param array<string, mixed>|null $body
     */
    public static function send(array $call, array $params, ?array $body): int
    {
        ['system' => $system, 'capability' => $capability, 'auth' => $auth] = $call;
        // the path as the wiring file has it: the filled one can hold a secret
        $name = sprintf('%s.%s %s %s: ', $system, $capability, $call['method'], $call['path']);
        $base = rtrim(self::env($call['env']) ?: $call['base'], '/');
        $missing = $auth !== null && self::env($auth['env']) === '' ? $auth['env'] : ($base === '' ? $call['env'] : null);
        if ($missing !== null) {
            throw new CallFailed($name . $missing . ' is not set');
        }
        $segments = [];
        foreach ($params as $param => $value) {
            $text = (string) self::typed('string', $value);
            if (in_array($text, ['', '.', '..'], true)) {
                throw new CallFailed(sprintf('%sthe path value %s is %s', $name, $param, json_encode($text)));
            }
            $segments['{' . $param . '}'] = rawurlencode($text);
        }
        $url = $base . strtr($call['path'], $segments);
        $payload = $body === null ? null : json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $last = '';
        $counts = false;
        for ($attempt = 1; $attempt <= max($call['times'], 1); $attempt++) {
            [$status, $error, $answer] = self::request($call['method'], $url, $payload, self::headers($auth));
            self::log(['externalCall' => $system . '.' . $capability, 'attempt' => $attempt, 'status' => $status]
                + ($error === null ? [] : ['error' => $error])
                + ($call['log'] && $error === null ? ['answer' => mb_substr($answer, 0, self::LOGGED_ANSWER_CHARS, 'UTF-8')] : []));
            if ($error === null && $status >= 200 && $status < 300) {
                return $status;
            }
            $counts = $counts || ($status > 0 && !in_array($status, self::TRANSIENT_STATUSES, true));
            $last = $error ?? 'HTTP ' . $status;
            if ($attempt < $call['times']) {
                usleep((int) ($call['backoff'] * $attempt * 1_000_000));
            }
        }

        throw new CallFailed($name . $last, 0, $counts ? null : new TransientFailure($name . $last));
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: ?string, 2: string} the status, 0 without an answer, one word for an answer that is not whole, and the answer
     */
    private static function request(string $method, string $url, ?string $body, array $headers): array
    {
        $status = 0;
        $call = curl_init($url);
        curl_setopt_array($call, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            // another address never gets the body, the credential or the key of this one
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => self::OUTBOUND_TIMEOUT_MS,
            // the status counts from the moment it arrives, whatever becomes of the body
            CURLOPT_HEADERFUNCTION => static function ($call, string $line) use (&$status): int {
                if (preg_match('#^HTTP/\S+\s+([2-9]\d\d)#', $line, $m) === 1) {
                    $status = (int) $m[1];
                }

                return strlen($line);
            },
        ] + ($body === null ? [CURLOPT_NOBODY => $method === 'HEAD'] : [CURLOPT_POSTFIELDS => $body]));
        $answer = curl_exec($call);
        $error = curl_errno($call);

        return [$status, match (true) {
            $error === CURLE_OK => null,
            $status > 0 => 'broken-answer',
            $error === CURLE_OPERATION_TIMEDOUT => 'timeout',
            in_array($error, [CURLE_URL_MALFORMAT, CURLE_COULDNT_RESOLVE_HOST], true) => 'dns',
            in_array($error, [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT, CURLE_SSL_CERTPROBLEM, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CACERT_BADFILE], true) => 'tls',
            $error === CURLE_COULDNT_CONNECT => 'refused',
            default => 'reset',
        }, is_string($answer) ? $answer : ''];
    }

    /** A value in the type the wiring file declares; a missing one stays null. */
    public static function typed(string $type, mixed $value): mixed
    {
        return match (true) {
            $value === null => null,
            $type === 'integer' => is_numeric($value) || is_bool($value) ? (int) $value : null,
            $type === 'number' => is_numeric($value) || is_bool($value) ? +$value : null,
            $type === 'boolean' => !in_array($value, [false, 0, 0.0, ''], true),
            $type === 'string' && !is_string($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            default => $value,
        };
    }

    /** A handler whose constraint does not hold makes no call; the event is done. */
    public static function skipped(string $handler, string $constraint): void
    {
        self::log(['handler' => $handler, 'event' => self::$delivery[1] ?? '', 'skipped' => $constraint]);
    }

    private static function env(string $name): string
    {
        return $name === '' ? '' : (string) getenv($name);
    }

    /** @param array<string, mixed> $line */
    public static function log(array $line): void
    {
        file_put_contents('php://stderr', json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }

    /**
     * @param array{kind: string, env: string, header: string}|null $auth
     * @return list<string>
     */
    private static function headers(?array $auth): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (self::$key !== null) {
            $headers[] = 'Idempotency-Key: ' . self::$key;
        }
        if ($auth !== null) {
            $secret = self::env($auth['env']);
            $headers[] = match ($auth['kind']) {
                'bearer' => 'Authorization: Bearer ' . $secret,
                'basic' => 'Authorization: Basic ' . base64_encode($secret),
                default => $auth['header'] . ': ' . $secret,
            };
        }

        return $headers;
    }
}
