<?php

declare(strict_types=1);

namespace App\Shared\Query;

/** A row as a slim read brings it: the columns the engine reads and, apart from them, the stored words it scores. */
final readonly class SlimCandidate
{
    /**
     * @param array<string, mixed> $row the asked columns, by row key
     * @param array<string, array{0: list<string>, 1: list<string>}> $words by search column: its first
     *     spellings and its second spellings; empty for a read without words
     */
    public function __construct(public array $row, public array $words = [])
    {
    }
}
