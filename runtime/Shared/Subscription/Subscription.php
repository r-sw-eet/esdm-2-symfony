<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\EventStore\StoredEvent;

/** One projection, policy, process manager feed or outbound handler, as the runner reads it. */
final readonly class Subscription
{
    /**
     * @param string $subject the subject the subscription reads under
     * @param list<string> $types its own event types; every other one is passed over
     * @param \Closure(array<string, mixed>): ?StoredEvent $check decodes a stored event; throws when it breaks its schema, so it counts instead of being applied; null: it belongs to nothing and is done at once
     * @param \Closure(StoredEvent): ?string $key the lane of an event; null: it touches nothing and is done at once
     * @param \Closure(StoredEvent): mixed $handle runs in a process of the pool
     * @param (\Closure(StoredEvent, mixed): void)|null $handled runs in the runner with what `$handle` returned
     */
    public function __construct(
        public string $id,
        public string $subject,
        public array $types,
        public \Closure $check,
        public \Closure $key,
        public \Closure $handle,
        public ?\Closure $handled = null,
    ) {
    }

    /** @param array<string, mixed> $raw whether a stored event is one of its types under its subject */
    public function handles(array $raw): bool
    {
        $subject = (string) ($raw['subject'] ?? '');

        return in_array((string) ($raw['type'] ?? ''), $this->types, true)
            && ($this->subject === '/' || $subject === $this->subject || str_starts_with($subject, $this->subject . '/'));
    }
}
