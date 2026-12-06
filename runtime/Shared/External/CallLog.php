<?php

declare(strict_types=1);

namespace App\Shared\External;

/** The answers of idempotent inbound routes, by the fingerprint of the call (0010 §3). */
interface CallLog
{
    /** @return array<string, mixed>|null */
    public function seen(string $fingerprint): ?array;

    /** @param array<string, mixed> $answer */
    public function remember(string $fingerprint, array $answer): void;
}
