<?php

declare(strict_types=1);

namespace App\Shared\Http;

/** What a caller sent does not fit the command (400 INVALID_INPUT). */
final class InvalidInput extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(string $message, public readonly array $details)
    {
        parent::__construct($message);
    }
}
