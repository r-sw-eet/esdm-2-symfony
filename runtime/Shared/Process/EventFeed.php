<?php

declare(strict_types=1);

namespace App\Shared\Process;

/** The store's one ordered feed (0006 §4). */
interface EventFeed
{
    /** The position of the newest event, or -1 for an empty store. */
    public function end(): int;

    /** @return list<FeedEvent> the events after a position, oldest first */
    public function after(int $position, int $limit): array;

    /** Waits until the store may hold a new event, at most this long. */
    public function wait(int $milliseconds): void;
}
