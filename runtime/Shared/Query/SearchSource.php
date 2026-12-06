<?php

declare(strict_types=1);

namespace App\Shared\Query;

/**
 * A search-index read model (0009) whose store keeps each row's words, as `QueryEngine::rowWords`
 * computes them, and the vocabulary of all rows.
 */
interface SearchSource extends RowSource
{
    /** @return list<string> every word some row stores: its search words, or with $branch its branch words */
    public function vocabulary(bool $branch): array;

    /**
     * @param list<list<string>> $any per query word, the stored words that match it
     * @param list<array{op: string, column: string, value: mixed}> $filters store forms the rows must also pass
     * @return list<array<string, mixed>> the rows that store a word of every list, in key order
     */
    public function withWords(array $any, array $filters = []): array;
}
