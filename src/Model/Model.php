<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

use Esdm\Generator\Rules\WiringFiles;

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
     * @param array{catalog: array<string, array{direction: string, category: ?string, capabilities: list<string>}>, handlers: list<array{name: string, delivery: string, handles: list<EventRef>, effects: list<array{type: string, system: string, rule: string}>, constraints: list<NamedRule>}>} $externalSystems (0010)
     * @param Findings $findings what the factory could not resolve or does not compile, so no document is dropped without a word
     */
    public function __construct(
        public readonly string $domain,
        public readonly array $boundedContexts,
        public readonly array $features = [],
        public readonly array $policies = [],
        public readonly array $boundaries = [],
        public readonly array $processManagers = [],
        public readonly array $externalSystems = ['catalog' => [], 'handlers' => []],
        public readonly Findings $findings = new Findings(),
        public WiringFiles $wiring = new WiringFiles(),
    ) {
    }

    public function event(EventRef $ref): ?Event
    {
        return $this->aggregate($ref->boundedContext, $ref->aggregate)?->event($ref->event);
    }

    /** @return array{Aggregate, Command}|null */
    public function command(CommandRef $ref): ?array
    {
        $aggregate = $this->aggregate($ref->boundedContext, $ref->aggregate);
        foreach ($aggregate->commands ?? [] as $command) {
            if ($command->name === $ref->command && $command->boundary === $ref->boundary) {
                return [$aggregate, $command];
            }
        }

        return null;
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
