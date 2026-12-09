<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use Amp\CancelledException;
use App\Shared\DomainViolation;
use MongoDB\Driver\Exception\AuthenticationException;
use MongoDB\Driver\Exception\ConnectionException;
use MongoDB\Driver\Exception\RuntimeException as MongoFailure;

/**
 * The failure rule's judgement (1002 sections 1 and 2): a lost race or a store out of reach is transient and
 * retried until it passes, a domain refusal ends a reaction, anything else counts towards the halt.
 */
final class Failure
{
    /** Failures not known to be transient before the subscription halts. */
    public const DETERMINISTIC_ATTEMPTS = 3;
    public const INITIAL_DELAY_MS = 500;
    public const MAX_DELAY_MS = 30_000;

    /** How many links of a cause chain are read. */
    public const CAUSE_DEPTH = 32;

    /** The fixed text of an error whose reading throws; the same in every generator. */
    public const UNREADABLE_ERROR = 'unreadable error';

    private const LOST_RACES = ['CONCURRENCY_CONFLICT', 'CONCURRENT_WRITE'];
    public const DOMAIN_REFUSALS = ['SUBJECT_NOT_PRISTINE', 'ILLEGAL_TRANSITION', 'GUARD_VIOLATION', 'INVARIANT_VIOLATION'];

    private const MONGO_TRANSIENT = [6, 7, 89, 91, 189, 9001, 10107, 11600, 11602, 13435, 13436];
    private const MONGO_RETRY_LABELS = ['RetryableWriteError', 'TransientTransactionError', 'ResetPool', 'PoolRequstedRetry'];
    // Unauthorized and AuthenticationFailed, and an index of the name or the keys with another definition
    private const MONGO_MISCONFIGURED = [13, 18, 68, 85, 86];

    /** The first link of the cause chain that says what it is decides. */
    public static function classify(\Throwable $error): FailureKind
    {
        foreach (self::causes($error) as $e) {
            $kind = self::kindOf($e);
            if ($kind !== null) {
                return $kind;
            }
        }

        return FailureKind::Fatal;
    }

    public static function isTransient(\Throwable $error): bool
    {
        return self::classify($error) === FailureKind::Transient;
    }

    /** A store set up wrong: credentials, database, host or schema (1002 section 11). */
    public static function isMisconfigured(\Throwable $error): bool
    {
        return self::classify($error) === FailureKind::Misconfigured;
    }

    /** A store host name that does not resolve: a wrong setup at boot only, since a resolver can be away later. */
    public static function isUnresolvedHost(\Throwable $error): bool
    {
        foreach (self::causes($error) as $e) {
            if ($e instanceof StoreFailure && $e->state === StoreFailure::UNRESOLVED) {
                return true;
            }
            // the read store's driver names it in its text only
            if ($e instanceof ConnectionException && preg_match('/failed to resolve|getaddrinfo/i', $e->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Any value can be thrown, and reading one can throw too: an unreadable one counts like any other failure.
     *
     * @return array{0: FailureKind, 1: string} its kind and its text
     */
    public static function reading(\Throwable $error): array
    {
        try {
            return [self::classify($error), self::describe($error)];
        } catch (\Throwable) {
            return [FailureKind::Fatal, self::UNREADABLE_ERROR];
        }
    }

    /** The pause before attempt n + 1: doubling from 500 ms, capped at 30 s. */
    public static function delay(int $attempt): int
    {
        return (int) min(self::MAX_DELAY_MS, self::INITIAL_DELAY_MS * 2 ** min(16, $attempt - 1));
    }

    /** The error and every cause under it, so a halt names the root cause and not only its wrapper. */
    public static function describe(\Throwable $error): string
    {
        return implode('; caused by ', array_map(static function (\Throwable $e): string {
            $class = strrchr('\\' . $e::class, '\\');
            $state = $e instanceof StoreFailure && $e->state !== '' ? ' ' . $e->state : '';

            return substr((string) $class, 1) . $state . ': ' . $e->getMessage();
        }, self::causes($error)));
    }

    /** One subscription id shape on both stores: `pm_trial_expiry_1`, `policy_stock_first_copy_1`. */
    public static function subscriptionId(string $kind, string $name): string
    {
        return $kind . '_' . self::snake($name) . '_1';
    }

    public static function snake(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name))), '_');
    }

    public static function now(?float $ms = null): string
    {
        $ms ??= microtime(true) * 1000;

        return gmdate('Y-m-d\TH:i:s', (int) floor($ms / 1000)) . sprintf('.%03dZ', (int) floor(fmod($ms, 1000)));
    }

    private static function kindOf(\Throwable $e): ?FailureKind
    {
        return match (true) {
            $e instanceof StoreFailure => $e->kind,
            // a cancel that is not the stop of the app: the stop itself ends the process
            $e instanceof TransientFailure, $e instanceof CancelledException => FailureKind::Transient,
            $e instanceof DomainViolation => match (true) {
                in_array($e->errorCode(), self::LOST_RACES, true) => FailureKind::Transient,
                in_array($e->errorCode(), self::DOMAIN_REFUSALS, true) => FailureKind::Refusal,
                default => FailureKind::Fatal,
            },
            // a write that lost its connection is wrapped, and the wrapper has neither code nor label: its cause decides
            $e instanceof MongoFailure => $e->getPrevious() instanceof MongoFailure ? null : self::readStoreKind($e),
            default => null,
        };
    }

    private static function readStoreKind(MongoFailure $e): FailureKind
    {
        $retryable = array_filter(self::MONGO_RETRY_LABELS, $e->hasErrorLabel(...)) !== [];

        return match (true) {
            $e instanceof AuthenticationException, in_array($e->getCode(), self::MONGO_MISCONFIGURED, true) => FailureKind::Misconfigured,
            $e instanceof ConnectionException => TlsHandshake::ofReadStore((string) getenv('MONGO_URL')) === null ? FailureKind::Transient : FailureKind::Fatal,
            $retryable, in_array($e->getCode(), self::MONGO_TRANSIENT, true) => FailureKind::Transient,
            default => FailureKind::Fatal,
        };
    }

    /** @return non-empty-list<\Throwable> */
    private static function causes(\Throwable $error): array
    {
        $chain = [$error];
        while (($e = end($chain)->getPrevious()) !== null && count($chain) < self::CAUSE_DEPTH) {
            $chain[] = $e;
        }

        return $chain;
    }
}
