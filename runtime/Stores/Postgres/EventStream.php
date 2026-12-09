<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/**
 * The store's events after a cursor, read in bursts: take() hands over every event that has arrived,
 * and with none it waits for the store's notification. A failed read throws, so the subscription's
 * rule judges it; the stream opens again from the cursor.
 */
final class EventStream
{
    /** The notification wakes a feed; this read is the fallback. */
    public const POLL_INTERVAL_MS = 2_000;

    private ?string $root = null;
    private int $cursor = -1;
    private float $readAt = 0.0;

    public function __construct(private readonly EventStore $store)
    {
    }

    /** Follows a subject and everything under it, after the given event id (-1 for the start). */
    public function observe(string $subject, int $after): void
    {
        $this->root = $subject;
        $this->cursor = $after;
        $this->readAt = 0.0;
    }

    /**
     * The events after the cursor, oldest first, at most $max; with none it waits up to $waitMs.
     *
     * @return list<array<string, mixed>> CloudEvents as the store hands them over
     */
    public function take(int $max, int $waitMs): array
    {
        if ($this->root === null) {
            throw new \RuntimeException('The stream is not open');
        }
        $until = self::now() + $waitMs;
        while (true) {
            if (self::now() >= $this->readAt) {
                $events = $this->store->after($this->cursor, $max, $this->root);
                if ($events !== []) {
                    $this->cursor = (int) $events[count($events) - 1]['id'];

                    return $events;
                }
                $this->readAt = self::now() + self::POLL_INTERVAL_MS;
            }
            $wait = min($until, $this->readAt) - self::now();
            if ($wait <= 0) {
                return [];
            }
            if ($this->store->wait((int) ceil($wait))) {
                $this->readAt = 0.0;
            }
        }
    }

    /** Whether the store takes the stream: every wait for events reads it. */
    public function answers(): bool
    {
        return $this->root !== null;
    }

    public function close(): void
    {
        $this->root = null;
        $this->store->closeReaders();
    }

    private static function now(): float
    {
        return hrtime(true) / 1e6;
    }
}
