<?php

declare(strict_types=1);

namespace App\Shared\Query;

/** The rows of one read model as the engine asks for them, so a store hands out only what a query needs. */
interface RowSource
{
    /** @return list<array<string, mixed>> every row, in key order */
    public function all(): array;

    /** @return list<array<string, mixed>> the rows whose column holds exactly this text, in key order */
    public function whereEquals(string $column, string $value): array;

    /**
     * @param list<array{op: string, column: string, value: mixed}> $filters store forms, as `StoreFilter` reads them
     * @return list<array<string, mixed>> at least the rows every filter admits, in key order
     */
    public function matching(array $filters): array;
}
