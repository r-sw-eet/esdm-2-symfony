<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/**
 * A `dynamic-consistency-boundary` (proposal 0007): the events it consults per instance, the keys
 * that pick an instance, and the invariants that must hold over the instance's events.
 */
final class Boundary
{
    /**
     * @param list<array{name: string, source: string, field: ?string, value: mixed}> $keys
     * @param list<array{aggregate: string, event: string, criteria: string}> $consults
     * @param list<array{name: string, rule: string}> $invariants
     */
    public function __construct(
        public readonly string $name,
        public readonly string $boundedContext,
        public readonly array $keys,
        public readonly array $consults,
        public readonly array $invariants,
        public readonly bool $feel,
    ) {
    }

    /** @return list<string> */
    public function keyNames(): array
    {
        return array_map(static fn (array $k): string => $k['name'], $this->keys);
    }

    public function consults(string $aggregate, string $event): bool
    {
        foreach ($this->consults as $consult) {
            if ($consult['aggregate'] === $aggregate && $consult['event'] === $event) {
                return true;
            }
        }

        return false;
    }
}
