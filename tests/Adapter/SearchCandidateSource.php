<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Query\QueryEngine;
use App\Shared\Query\SearchSource;

/** A store that keeps each row's words, as the projectors do, and counts the rows it hands out. */
final class SearchCandidateSource implements SearchSource
{
    public int $handed = 0;

    /** @var list<array{words: list<string>, branch: list<string>}> */
    private array $words = [];

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>|null $search
     */
    public function __construct(private readonly array $rows, ?array $search)
    {
        foreach ($rows as $row) {
            $this->words[] = $search !== null ? QueryEngine::rowWords($search, $row) : ['words' => [], 'branch' => []];
        }
    }

    public function all(): array
    {
        return $this->hand($this->rows);
    }

    public function whereEquals(string $column, string $value): array
    {
        return $this->hand(array_values(array_filter($this->rows, static fn (array $r): bool => ($r[$column] ?? null) === $value)));
    }

    public function vocabulary(bool $branch): array
    {
        $all = array_merge(...array_map(static fn (array $w): array => $w[$branch ? 'branch' : 'words'], $this->words));

        return array_values(array_unique($all));
    }

    public function matching(array $filters): array
    {
        return $this->hand(array_values(array_filter($this->rows, static fn (array $r): bool => self::admits($filters, $r))));
    }

    public function withWords(array $any, array $filters = []): array
    {
        $out = [];
        foreach ($this->rows as $i => $row) {
            foreach ($any as $words) {
                if (array_intersect($this->words[$i]['words'], $words) === []) {
                    continue 2;
                }
            }
            if (self::admits($filters, $row)) {
                $out[] = $row;
            }
        }

        return $this->hand($out);
    }

    /**
     * What a store's index answers for the filters: plain equality, no FEEL.
     *
     * @param list<array{op: string, column: string, value: mixed}> $filters
     * @param array<string, mixed> $row
     */
    public static function admits(array $filters, array $row): bool
    {
        foreach ($filters as $f) {
            $v = $row[$f['column']] ?? null;
            $ok = match ($f['op']) {
                'eq' => $v == $f['value'],
                'in' => in_array($v, (array) $f['value'], false),
                'has' => in_array($f['value'], (array) $v, false),
                'hasAny' => array_intersect((array) $v, (array) $f['value']) !== [],
            };
            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function hand(array $rows): array
    {
        $this->handed += count($rows);

        return $rows;
    }
}
