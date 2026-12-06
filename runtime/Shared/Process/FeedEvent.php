<?php

declare(strict_types=1);

namespace App\Shared\Process;

use App\Shared\EventStore\EventSchema;

/**
 * One event of the store's global order, as a process manager or handler reads it. A feed hands it
 * over undecoded; decoding is a step of the subscription, so an event it cannot read is its failure.
 */
final readonly class FeedEvent
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $raw the event as the store sent it, before decoding
     * @param array<string, array<string, string>> $fields the model's field types per store type
     */
    public function __construct(
        public int $position,
        public string $type,
        public array $data,
        public \DateTimeImmutable $time,
        public ?array $raw = null,
        private array $fields = [],
    ) {
    }

    /**
     * @param array<string, mixed> $raw a CloudEvent as the store sends it
     * @param array<string, array<string, string>> $fields
     */
    public static function of(array $raw, array $fields = []): self
    {
        return new self((int) ($raw['id'] ?? -1), (string) ($raw['type'] ?? ''), [], new \DateTimeImmutable('@0'), $raw, $fields);
    }

    /** @throws \App\Shared\EventStore\UndecodableEvent */
    public function decoded(): self
    {
        if ($this->raw === null) {
            return $this;
        }
        $event = EventSchema::decode($this->raw, $this->fields);

        return new self($this->position, $this->type, $event->payload, $event->time);
    }
}
