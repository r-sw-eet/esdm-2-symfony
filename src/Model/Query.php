<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

final class Query
{
    /**
     * @param list<array{name: string, rule: string}> $constraints
     * @param array<string, string> $annotations
     * @param array<string, mixed> $rawParameters the parameters' JSON Schema as written
     */
    public function __construct(
        public readonly string $name,
        public readonly string $domain,
        public readonly string $boundedContext,
        public readonly string $readModel,
        public readonly Schema $parameters,
        public readonly array $constraints = [],
        public readonly array $annotations = [],
        public readonly bool $listResult = true,
        public readonly array $rawParameters = [],
        public readonly ?string $paradigm = null,
    ) {
    }

    /** Proposal 0008 opts in per query: its constraints are FEEL; without it they are prose and not applied. */
    public function usesQueryParameters(): bool
    {
        return ($this->annotations['esdm-extensions.io/lang'] ?? '') === 'feel';
    }

    public function annotation(string $key): ?string
    {
        return $this->annotations[$key] ?? null;
    }
}
