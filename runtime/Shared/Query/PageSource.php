<?php

declare(strict_types=1);

namespace App\Shared\Query;

/** A store that filters, orders, pages and counts a list itself, so it hands out one page, not every row. */
interface PageSource
{
    /**
     * @param list<array{op: string, column: string, value: mixed}> $filters exact store forms: they admit what the constraints admit
     * @param list<array{column: string, desc: bool, text: bool}> $order store columns in turn, the row key last; text compares bytes
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function page(array $filters, array $order, int $limit, int $offset): array;
}
