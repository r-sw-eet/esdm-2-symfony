<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/**
 * A `process-manager` (proposal 0006): instances keyed by a correlation field, started by events,
 * driven by reactions to events and timers, retired when an end condition holds.
 */
final class ProcessManager
{
    /**
     * @param list<EventRef> $startsWhen
     * @param list<NamedRule> $endsWhen
     * @param list<array{name: string, after: ?array{value: int|float, unit: string}, at: ?string}> $timers
     * @param list<array{event: ?EventRef, timer: ?string, rule: string, setTimers: list<string>, cancelTimers: list<string>, emits: list<CommandRef>}> $reactions
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $feel,
        public readonly string $correlationSource,
        public readonly string $correlationField,
        public readonly Schema $state,
        public readonly array $startsWhen,
        public readonly array $endsWhen,
        public readonly array $timers,
        public readonly array $reactions,
        public readonly string $deliveryGuarantee,
        public readonly string $idempotencyOwner,
    ) {
    }

    /** @return array{name: string, after: ?array{value: int|float, unit: string}, at: ?string}|null */
    public function timer(string $name): ?array
    {
        foreach ($this->timers as $timer) {
            if ($timer['name'] === $name) {
                return $timer;
            }
        }

        return null;
    }

    /**
     * Every event the feed reads: the start events and the event triggers (0006 §4).
     *
     * @return list<EventRef>
     */
    public function feedEvents(): array
    {
        $out = [];
        foreach ([...$this->startsWhen, ...array_filter(array_column($this->reactions, 'event'))] as $ref) {
            $out[$ref->boundedContext . '/' . $ref->aggregate . '/' . $ref->event] = $ref;
        }

        return array_values($out);
    }
}
