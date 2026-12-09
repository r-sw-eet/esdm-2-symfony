<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Amp\Postgres\PostgresQueryError;
use Amp\Sql\SqlConnectionException;
use App\Shared\Subscription\FailureKind;
use App\Shared\Subscription\StoreFailure;

/** What the PostgreSQL drivers throw, judged by its SQLSTATE (1002 section 14). */
final class SqlFailure
{
    /** The server takes no writes: a former primary. */
    public const READ_ONLY = '25006';

    private const TRANSIENT = '/^(08(?!P01)...|57P0[123]|57014|53[123]00|25006|40001|40P01|55P03|25P03)$/';
    private const MISCONFIGURED = '/^(28...|3D000|42P01|42703|42501|42P07|42710)$/';

    /** libpq gives no SQLSTATE for a connection it could not open, only the text of the server or of the resolver. */
    private const REFUSED_LOGIN = [
        '/password authentication failed|no password supplied/i' => '28P01',
        '/no pg_hba\.conf entry|role "[^"]*" (does not exist|is not permitted)/i' => '28000',
        '/database "[^"]*" does not exist/i' => '3D000',
        '/permission denied for database/i' => '42501',
        '/could not translate host name/i' => StoreFailure::UNRESOLVED,
    ];
    private const TLS = '/SSL error|certificate|does not support SSL|tlsv1|unsupported protocol/i';

    /** The failure in the family's terms; an error that is no driver's stays what it is. */
    public static function classify(\Throwable $e): \Throwable
    {
        if ($e instanceof PostgresQueryError) {
            return self::state((string) ($e->getDiagnostics()['sqlstate'] ?? ''), $e->getMessage(), $e);
        }
        if ($e instanceof SqlConnectionException || self::isLostInTheLoop($e)) {
            return self::connection('08006', $e);
        }

        return $e;
    }

    public static function state(string $state, string $message, ?\Throwable $previous = null): StoreFailure
    {
        $kind = match (true) {
            preg_match(self::TRANSIENT, $state) === 1, $state === StoreFailure::UNRESOLVED => FailureKind::Transient,
            preg_match(self::MISCONFIGURED, $state) === 1 => FailureKind::Misconfigured,
            default => FailureKind::Fatal,
        };

        return new StoreFailure($kind, $message, $state, $previous);
    }

    public static function timeout(string $message, ?\Throwable $previous = null): StoreFailure
    {
        return StoreFailure::unreachable($message, 'timeout', $previous);
    }

    private static function connection(string $state, \Throwable $e): StoreFailure
    {
        // what fails before the first byte, such as an unknown host, has its text in the cause alone
        $text = $e->getMessage() . ' ' . $e->getPrevious()?->getMessage();
        foreach (self::REFUSED_LOGIN as $pattern => $known) {
            if (preg_match($pattern, $text) === 1) {
                return self::state($known, $e->getMessage(), $e);
            }
        }
        if ($state === '08P01' || preg_match(self::TLS, $text) === 1) {
            return StoreFailure::refused($e->getMessage(), $state, $e);
        }

        return StoreFailure::unreachable($e->getMessage(), $state, $e);
    }

    /** A connection cut under a call ends the driver's watcher, and the event loop or the handle reports that. */
    private static function isLostInTheLoop(\Throwable $e): bool
    {
        return $e::class === \Error::class && (
            $e->getMessage() === 'The connection to the database has been closed'
            || str_starts_with($e->getMessage(), 'Event loop terminated without resuming the current suspension')
        );
    }
}
