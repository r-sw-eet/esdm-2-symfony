<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Subscription\Feed;
use App\Shared\Subscription\StoreFailure;

/** An EventSourcingDB observe stream read in bursts: take() hands over every event that has arrived. */
final class EventStream
{
    private ?Exchange $exchange = null;
    private float $openedAt = 0.0;

    public function __construct(private readonly StoreConnection $connection)
    {
    }

    /** Observes a subject and everything under it, after the given event id (-1 for the start). */
    public function observe(string $subject, int $after): void
    {
        $this->close();
        $bound = $after < 0 ? [] : ['lowerBound' => ['id' => (string) $after, 'type' => 'exclusive']];
        $this->exchange = $this->connection->observe(['subject' => $subject, 'options' => ['recursive' => true] + $bound]);
        $this->openedAt = microtime(true);
    }

    /**
     * The events that have arrived, oldest first, at most $max; with none, it waits up to $waitMs. A stream that
     * ended or stands still throws.
     *
     * @return list<array<string, mixed>> CloudEvents as the store sends them
     */
    public function take(int $max, int $waitMs): array
    {
        $exchange = $this->exchange ?? throw new \LogicException('the stream is not open');
        $events = [];
        $until = microtime(true) + $waitMs / 1000;
        do {
            $exchange->pump(max(0.0, $until - microtime(true)), $max);
            foreach ($exchange->lines($max, Feed::PAGE_BYTES) as $line) {
                $event = StoreConnection::data($line, 'event');
                if ($event !== null) {
                    $events[] = $event;
                }
            }
            if ($events === [] && $exchange->hasEnded()) {
                throw StoreFailure::unreachable('EventSourcingDB ended the observe stream', 'ended');
            }
        } while ($events === [] && microtime(true) < $until);

        return $events;
    }

    /** Whether the stream goes: it has stayed open for as long as the store may be silent. */
    public function answers(): bool
    {
        return $this->exchange !== null && $this->exchange->status() === 200 && microtime(true) - $this->openedAt >= StoreConnection::STALL_MS / 1000;
    }

    public function close(): void
    {
        $this->exchange?->close();
        $this->exchange = null;
    }
}
