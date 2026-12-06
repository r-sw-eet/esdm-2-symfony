<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** The durable cursor port (1001 M7): the last event a subscription handled or passed over. */
interface Cursors
{
    /** The last event done with; null before the first (a new subscription, or one that started on an empty store). */
    public function position(string $id): ?int;

    /**
     * Fixes the start of a subscription that has no cursor yet: at $start, or with no position while
     * $start is below 0 (the beginning). A cursor already fixed, even without a position, stays.
     */
    public function ensure(string $id, int $start): void;

    /** Moves the cursor forward, never back. */
    public function advance(string $id, int $position): void;
}
