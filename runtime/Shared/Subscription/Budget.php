<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** How much a lane takes in at once. */
final class Budget
{
    /** Events read ahead of a pass, and instances a process pass reads: it bounds the lane's memory. */
    public const READ_AHEAD = 100;

    /** Events one feed read takes at most (1001 M8 FEED_PAGE). */
    public const FEED_PAGE = 100;

    /** How long a feed with nothing new waits before it reads again, beside the store's wake-up. */
    public const POLL_INTERVAL_MS = 2000;
}
