<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\DomainViolation;

/**
 * The failure rule's judgement (1002 sections 1 and 2): a lost race or a store that is briefly
 * unreachable is transient and retried until it passes; a domain refusal ends a reaction; anything
 * else is tried DETERMINISTIC_ATTEMPTS times. A configuration error is never transient.
 */
final class Failure
{
    public const TRANSIENT = FailureKind::Transient;
    public const REFUSAL = FailureKind::Refusal;
    public const MISCONFIGURED = FailureKind::Misconfigured;
    public const FATAL = FailureKind::Fatal;

    public const DETERMINISTIC_ATTEMPTS = 3;

    /** The fixed text of an error whose own text, code or cause throws when read; it is judged fatal. */
    public const UNREADABLE = 'unreadable error';

    /** How deep a cause chain is read: a longer one is judged by its first links. */
    public const CHAIN_LINKS = 32;
    public const INITIAL_DELAY_MS = 500;
    public const MAX_DELAY_MS = 30_000;

    /** A subscription that retries a transient failure for longer than this reads DEGRADED in /health. */
    public const DEGRADED_AFTER_MS = 300_000;

    private const LOST_RACES = ['CONCURRENCY_CONFLICT', 'CONCURRENT_WRITE'];
    /** the business rule says no (1002 section 6, D12): final after one send; any other refusal counts */
    public const DOMAIN_REFUSALS = ['ILLEGAL_TRANSITION', 'GUARD_VIOLATION', 'INVARIANT_VIOLATION'];
    private const LOST_RACE_CLASSES = '/(^|\\\\)(ConcurrencyViolation|TransientFailure|ReadTimeout)$/';
    private const CONNECTIVITY = '/Connection(Exception|Lost|Refused|Stalled|Timeout|TimeoutException)|HeartbeatTimeout|ServerSelection|ConnectionTimedOut|connection (refused|reset|closed|terminated|timed out)|could not connect|server has gone away|no suitable servers|failed to connect|couldn\'t connect|operation timed out|broken pipe|ECONNREFUSED|ECONNRESET|ETIMEDOUT|EPIPE'
        . '|' . self::SQL_STATES . '|' . self::NO_SQL_STATE . '|' . self::NAME_LOOKUP . '/i';
    // connection lost or refused (08, not the protocol violation 08P01), too many connections, serialization failure, deadlock, a server that shuts down or starts
    private const SQL_STATES = 'SQLSTATE\[(08(?!P01)[0-9A-Z]{3}|53300|40001|40P01|57P0[123])\]';
    // what the driver reports without a state: a connection the server closed, a server not ready yet
    private const NO_SQL_STATE = 'closed the connection|no connection to the server|connection to server [^\n]*failed|the database system is (starting up|shutting down|in recovery mode)';
    // a name that does not resolve: a configuration error at boot, a DNS blip after it
    // Unauthorized and AuthenticationFailed, and an index of that name or keys with other options
    private const MONGO_MISCONFIGURED = [13, 18, 68, 85, 86];
    private const MONGO_TRANSIENT = [6, 7, 89, 91, 189, 9001, 10107, 11600, 11602, 13435, 13436];
    private const MONGO_RETRY_LABELS = ['RetryableWriteError', 'TransientTransactionError', 'ResetPool', 'PoolRequstedRetry'];
    private const NAME_LOOKUP = 'could not translate host name|name or service not known|name resolution|getaddrinfo|could not resolve host|failed to resolve';
    // a wrong credential, a missing database or table, a name the schema already holds otherwise: no retry gets past them
    private const CONFIGURATION = '/SQLSTATE\[(28[0-9A-Z]{3}|3D000|42P01|42P07|42710)\]|password authentication failed|no pg_hba\.conf entry|database "[^"]*" does not exist|relation "[^"]*" does not exist|role "[^"]*" does not exist|Authentication failed|not authorized on|requires authentication|is not an EventSourcingDB/i';

    public static function classify(\Throwable $error, bool $booted = true): FailureKind
    {
        try {
            return self::judge($error, $booted);
        } catch (\Throwable) {
            return self::FATAL;
        }
    }

    private static function judge(\Throwable $error, bool $booted): FailureKind
    {
        if (self::isConfiguration($error, !$booted)) {
            return self::MISCONFIGURED;
        }
        if (self::isTransient($error)) {
            return self::TRANSIENT;
        }
        foreach (self::chain($error) as $e) {
            if ($e instanceof DomainViolation) {
                return self::REFUSAL;
            }
        }

        return self::FATAL;
    }

    /** The business rule said no; a subject the store cannot hold has no aggregate, so it is an unknown one. */
    public static function isDomainRefusal(\Throwable $error): bool
    {
        try {
            return self::refused($error);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function refused(\Throwable $error): bool
    {
        foreach (self::chain($error) as $e) {
            if (method_exists($e, 'errorCode') && in_array($e->errorCode(), self::DOMAIN_REFUSALS, true)) {
                return true;
            }
        }

        return false;
    }

    public static function isTransient(\Throwable $error): bool
    {
        try {
            return self::transient($error);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function transient(\Throwable $error): bool
    {
        if (self::isConfiguration($error)) {
            return false;
        }
        $chain = [];
        foreach (self::chain($error) as $e) {
            if (method_exists($e, 'errorCode') && in_array($e->errorCode(), self::LOST_RACES, true)) {
                return true;
            }
            if (is_a($e, 'Amp\Sql\SqlConnectionException') && preg_match(self::TLS, $e->getMessage()) === 1) {
                return false;
            }
            if (self::isReadStoreTransient($e) || self::isTransport($e)) {
                return true;
            }
            $chain[] = ['class' => $e::class, 'message' => $e->getMessage()];
        }

        return self::isTransientChain($chain);
    }

    /**
     * The database driver's own transport failure (refused, reset, closed by the peer, a handle closed under
     * the call): an outage whatever its text, except a TLS failure, which no retry gets past.
     */
    private static function isTransport(\Throwable $e): bool
    {
        $transport = is_a($e, 'Amp\Sql\SqlConnectionException')
            || ($e::class === \Error::class && $e->getMessage() === 'The connection to the database has been closed');

        return $transport && preg_match(self::TLS, $e->getMessage()) !== 1;
    }

    /** A failed TLS handshake, certificate or version counts; a peer closing an established TLS link (EOF, SYSCALL, closed) is an outage. */
    public const TLS = '/certificate|handshake|SSL_connect|wrong version number|unsupported protocol|tlsv1 alert|SSL is not enabled|does not support SSL/i';

    /**
     * The error and its causes, at most CHAIN_LINKS of them.
     *
     * @return list<\Throwable>
     */
    private static function chain(\Throwable $error): array
    {
        $chain = [];
        for ($e = $error; $e !== null && count($chain) < self::CHAIN_LINKS; $e = $e->getPrevious()) {
            $chain[] = $e;
        }

        return $chain;
    }

    /** The read store's own word: a code or a retry label of a call that may pass when made again. */
    private static function isReadStoreTransient(\Throwable $e): bool
    {
        if (!str_starts_with($e::class, 'MongoDB\\')) {
            return false;
        }
        if (in_array($e->getCode(), self::MONGO_TRANSIENT, true)) {
            return true;
        }
        foreach (self::MONGO_RETRY_LABELS as $label) {
            if (method_exists($e, 'hasErrorLabel') && $e->hasErrorLabel($label)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A wrong credential, database or table, which no retry gets past. At boot an unresolvable host is
     * one too; once the app runs, it is a DNS blip and transient.
     */
    public static function isConfiguration(\Throwable $error, bool $booting = false): bool
    {
        try {
            return self::configuration($error, $booting);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function configuration(\Throwable $error, bool $booting): bool
    {
        foreach (self::chain($error) as $e) {
            // an HTTP store answers a refused credential with 401 or 403 as the exception code
            if (!$e instanceof \PDOException && in_array($e->getCode(), [401, 403], true)) {
                return true;
            }
            if (str_starts_with($e::class, 'MongoDB\\') && in_array($e->getCode(), self::MONGO_MISCONFIGURED, true)) {
                return true;
            }
            $text = $e::class . ' ' . $e->getMessage();
            if (preg_match(self::CONFIGURATION, $text) === 1) {
                return true;
            }
            if ($booting && preg_match('/' . self::NAME_LOOKUP . '/i', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The same judgement over a recorded error: the class and message of each throwable in the chain.
     *
     * @param list<array{class?: string, message?: string}> $chain
     */
    public static function isTransientChain(array $chain): bool
    {
        foreach ($chain as $entry) {
            if (preg_match(self::CONFIGURATION, (string) ($entry['class'] ?? '') . ' ' . (string) ($entry['message'] ?? '')) === 1) {
                return false;
            }
        }
        foreach ($chain as $entry) {
            $class = (string) ($entry['class'] ?? '');
            if (preg_match(self::LOST_RACE_CLASSES, $class) === 1) {
                return true;
            }
            if (preg_match(self::CONNECTIVITY, $class . ' ' . (string) ($entry['message'] ?? '')) === 1) {
                return true;
            }
        }

        return false;
    }

    /** The pause before attempt n + 1: doubling from 500 ms, capped at 30 s. */
    public static function delayMs(int $attempt): int
    {
        return (int) min(self::MAX_DELAY_MS, self::INITIAL_DELAY_MS * 2 ** max(0, min(16, $attempt - 1)));
    }

    /** The error and every cause under it, so a halt names the root cause and not only its wrapper. */
    public static function describe(\Throwable $error): string
    {
        $parts = [];
        foreach (self::chain($error) as $e) {
            $class = strrchr($e::class, '\\');
            $text = self::message($e);
            $part = $text === self::UNREADABLE ? $text : ($class === false ? $e::class : substr($class, 1)) . ': ' . $text;
            if (!in_array($part, $parts, true)) {
                $parts[] = $part;
            }
        }

        return implode(', caused by ', $parts);
    }

    /** The error's own text, or the fixed text when reading it throws. */
    public static function message(\Throwable $error): string
    {
        try {
            return $error->getMessage();
        } catch (\Throwable) {
            return self::UNREADABLE;
        }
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

    public static function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }
}
