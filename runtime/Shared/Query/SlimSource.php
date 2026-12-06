<?php

declare(strict_types=1);

namespace App\Shared\Query;

/**
 * A search store that hands out slim candidates: only the columns the engine ranks, filters and
 * counts on, and per search field the stored words a query word can match. Whole rows are read
 * for the page alone.
 */
interface SlimSource extends SearchSource
{
    /**
     * @param list<string> $columns the row keys the engine reads
     * @param list<array{op: string, column: string, value: mixed}> $filters store forms the rows must also pass
     * @param list<list<string>>|null $any per query word, the stored words that match it; null for every row
     * @param list<string> $wanted the stored words a candidate keeps
     * @return list<SlimCandidate> in key order; with words, each brings its search columns' first
     *     and second spellings among $wanted
     */
    public function slim(array $columns, array $filters, ?array $any, array $wanted): array;

    /**
     * @param list<string> $keys
     * @return array<string, array<string, mixed>> the whole rows by key; a key no row has is left out
     */
    public function byKeys(array $keys): array;

    /**
     * @param array<string, list<array{op: string, column: string, value: mixed}>> $facets per column the filters its rows pass
     * @return array<string, array<string, int>> per column and value, the rows the filters admit that hold it, each row once
     */
    public function facetCounts(array $facets): array;

    /**
     * The rows nearest to a point, ranked by the store's own distance: every row within a margin of
     * the one at `$reach`, so no row an exact ranking puts among the first `$reach` is left out.
     *
     * @param list<string> $columns
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @param array{lat: string, lng: string} $geo
     * @return array{rows: list<array<string, mixed>>, total: int} total counts every row the filters admit
     */
    public function nearest(array $columns, array $filters, array $geo, float $lat, float $lng, int $reach): array;
}
