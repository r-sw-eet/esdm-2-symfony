<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * The events of one subscription in flight, in stream order (1001 M8): the cursor may only move over
 * the gap-free prefix of finished events, so an event still running or stuck holds it before itself.
 */
final class Window
{
    /** @var array<int, int> position by ticket, in the order admitted */
    private array $open = [];

    /** @var array<int, true> */
    private array $finished = [];

    private int $next = 0;

    public function admit(int $position): int
    {
        $this->open[$this->next] = $position;

        return $this->next++;
    }

    /** The new savable position when the finished prefix grew, else null. */
    public function done(int $ticket): ?int
    {
        $this->finished[$ticket] = true;
        $grew = null;
        while ($this->open !== []) {
            $first = (int) array_key_first($this->open);
            if (!isset($this->finished[$first])) {
                break;
            }
            $grew = $this->open[$first];
            unset($this->open[$first], $this->finished[$first]);
        }

        return $grew;
    }

    public function inFlight(): int
    {
        return count($this->open);
    }
}
