<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** One domain event the decider produced: CloudEvents `type` plus its payload. */
final readonly class DomainEvent
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public string $type,
        public array $data,
    ) {
    }
}
