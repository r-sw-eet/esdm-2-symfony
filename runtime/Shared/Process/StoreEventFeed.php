<?php

declare(strict_types=1);

namespace App\Shared\Process;

use App\Shared\EventStore\EventStore;

/** The event store's one global order (0006 §4), read through the store port. */
final class StoreEventFeed implements EventFeed
{
    /** @param array<string, array<string, string>> $fields the model's field types per store type, for decoding */
    public function __construct(private readonly EventStore $store, private readonly array $fields = [])
    {
    }

    public function end(): int
    {
        return $this->store->head();
    }

    public function after(int $position, int $limit): array
    {
        return array_map(fn (array $raw): FeedEvent => FeedEvent::of($raw, $this->fields), $this->store->after($position, $limit));
    }

    public function wait(int $milliseconds): void
    {
        $this->store->wait($milliseconds);
    }
}
