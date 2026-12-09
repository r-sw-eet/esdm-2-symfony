<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** What a store module says about a failed call of its driver: the kind decides, never the text. */
final class StoreFailure extends \RuntimeException
{
    /** The state of a host name that does not resolve: a wrong setup at boot, an outage after it. */
    public const UNRESOLVED = 'unresolved host';

    /** @param string $state the driver's own code: an SQLSTATE, an HTTP status, a cURL code */
    public function __construct(public readonly FailureKind $kind, string $message, public readonly string $state = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function unreachable(string $message, string $state = '', ?\Throwable $previous = null): self
    {
        return new self(FailureKind::Transient, $message, $state, $previous);
    }

    public static function misconfigured(string $message, string $state = '', ?\Throwable $previous = null): self
    {
        return new self(FailureKind::Misconfigured, $message, $state, $previous);
    }

    public static function refused(string $message, string $state = '', ?\Throwable $previous = null): self
    {
        return new self(FailureKind::Fatal, $message, $state, $previous);
    }
}
