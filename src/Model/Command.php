<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

final class Command
{
    /**
     * @param list<string> $publishes
     * @param ?string $boundary the boundary the command is bound to (0007 section 8); null for a command of an aggregate
     * @param list<string> $allowedWhileBroken the invariants that do not stop the command while they are broken already (0002)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $domain,
        public readonly string $boundedContext,
        public readonly string $aggregate,
        public readonly Schema $data,
        public readonly array $publishes,
        public readonly Lifecycle $lifecycle,
        public readonly ?string $boundary = null,
        public readonly array $allowedWhileBroken = [],
    ) {
    }

    public function primaryEvent(): ?string
    {
        return $this->publishes[0] ?? null;
    }
}
