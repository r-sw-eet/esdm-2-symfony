<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/**
 * The resolved, framework-agnostic ESDM model: a domain with its bounded
 * contexts and the aggregates/events/commands/read-models/queries inside them,
 * with all cross-references already wired. Adapters consume this; they never
 * touch raw YAML.
 */
final class Model
{
    /**
     * @param list<BoundedContext> $boundedContexts
     * @param list<Feature>        $features GWT scenarios (extension docs)
     * @param list<Policy>         $policies event→command reactions
     * @param list<Boundary>       $boundaries dynamic consistency boundaries (0007)
     * @param list<ProcessManager> $processManagers (0006)
     * @param array<string, mixed> $externalSystems catalog and wiring (0010)
     */
    public function __construct(
        public readonly string $domain,
        public readonly array $boundedContexts,
        public readonly array $features = [],
        public readonly array $policies = [],
        public readonly array $boundaries = [],
        public readonly array $processManagers = [],
        public readonly array $externalSystems = [],
    ) {
    }

    /**
     * The boundaries that check a write of this aggregate's event (0007 §3).
     *
     * @return list<Boundary>
     */
    public function boundariesFor(string $boundedContext, string $aggregate, string $event): array
    {
        return array_values(array_filter(
            $this->boundaries,
            static fn (Boundary $b): bool => $b->feel && $b->boundedContext === $boundedContext && $b->consults($aggregate, $event),
        ));
    }

    public function aggregate(string $boundedContext, string $name): ?Aggregate
    {
        foreach ($this->boundedContexts as $context) {
            if ($context->name !== $boundedContext) {
                continue;
            }
            foreach ($context->aggregates as $aggregate) {
                if ($aggregate->name === $name) {
                    return $aggregate;
                }
            }
        }

        return null;
    }

    /** @return list<Aggregate> */
    public function aggregates(): array
    {
        $aggregates = [];
        foreach ($this->boundedContexts as $context) {
            foreach ($context->aggregates as $aggregate) {
                $aggregates[] = $aggregate;
            }
        }

        return $aggregates;
    }
}
