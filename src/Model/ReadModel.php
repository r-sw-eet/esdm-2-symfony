<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

final class ReadModel
{
    /**
     * @param list<Projection> $projections
     * @param array<string, string> $annotations
     * @param list<string> $requiredColumns
     * @param array<string, array<string, mixed>> $rawColumns the schema's properties as written
     */
    public function __construct(
        public readonly string $name,
        public readonly string $domain,
        public readonly string $boundedContext,
        public readonly ?string $paradigm,
        public readonly Schema $columns,
        public readonly array $projections,
        public readonly array $annotations = [],
        public readonly array $requiredColumns = [],
        public readonly array $rawColumns = [],
    ) {
    }

    public function annotation(string $key): ?string
    {
        return $this->annotations[$key] ?? null;
    }

    /** The column that addresses a row: the identity, else the first one. */
    public function key(): string
    {
        foreach ($this->columns as $column) {
            if ($column->isIdentity) {
                return $column->name;
            }
        }

        return $this->columns->fields[0]->name ?? 'id';
    }

    /** The JSON Schema `format` of a column, such as `date`. */
    public function format(string $column): ?string
    {
        $format = $this->rawColumns[$column]['format'] ?? null;

        return is_string($format) ? $format : null;
    }

    public function projectsEvent(string $event): bool
    {
        foreach ($this->projections as $projection) {
            if ($projection->event === $event) {
                return true;
            }
        }

        return false;
    }
}
