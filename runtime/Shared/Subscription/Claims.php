<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * The event an at-most-once delivery is in the middle of, kept beside the cursor: a claim found at a
 * restart means the call may have gone out, so it is sent again with the same idempotency key.
 */
interface Claims
{
    public function claim(string $id, int $position): void;

    public function claimed(string $id): ?int;

    public function unclaim(string $id): void;
}
