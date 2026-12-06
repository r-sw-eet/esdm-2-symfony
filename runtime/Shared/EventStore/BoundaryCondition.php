<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/**
 * A 0007 boundary precondition for one instance: no event of the instance may have been written
 * after the position the decision read it at. Each store judges it at the append (1001 M15 guard).
 */
final readonly class BoundaryCondition
{
    /**
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     */
    public function __construct(
        public string $boundary,
        public array $keys,
        public int $position,
    ) {
    }
}
