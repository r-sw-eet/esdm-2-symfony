<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/**
 * The one 0007 precondition of a write: no event of the instances it touches came after the position the decision read
 * them at. Each store judges it at the append (1001 M15 guard).
 *
 * @phpstan-type Clause array{type: string, data: array<string, mixed>}
 */
final readonly class BoundaryCondition
{
    /**
     * @param list<Clause> $clauses an event of the instances has one of the types, and the values of its payload
     * @param string $boundary the one a write that lost its races is refused by
     */
    public function __construct(public array $clauses, public int $position, public string $boundary)
    {
    }
}
