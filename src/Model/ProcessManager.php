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
     * @param list<array{boundedContext: string, aggregate: string, event: string}> $startsWhen
     * @param list<array{name: string, condition: string}> $endsWhen
     * @param list<array{name: string, after: ?array{value: int, unit: string}, at: ?string}> $timers
     * @param list<array{event: ?array{boundedContext: string, aggregate: string, event: string}, timer: ?string, rule: string, setTimers: list<string>, cancelTimers: list<string>, emits: list<array{boundedContext: string, aggregate: string, command: string}>}> $reactions
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $feel,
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

    /** @param array<string, mixed> $document */
    public static function fromDocument(array $document, bool $feel): self
    {
        $ref = static fn (array $r): array => [
            'boundedContext' => (string) ($r['boundedContext'] ?? 'default'),
            'aggregate' => (string) ($r['aggregate'] ?? ''),
            'event' => (string) ($r['event'] ?? ''),
        ];

        $timers = [];
        foreach ((array) ($document['timers'] ?? []) as $timer) {
            $after = isset($timer['after']) ? ['value' => (int) ($timer['after']['value'] ?? 0), 'unit' => (string) ($timer['after']['unit'] ?? 'seconds')] : null;
            $timers[] = ['name' => (string) ($timer['name'] ?? ''), 'after' => $after, 'at' => isset($timer['at']) ? (string) $timer['at'] : null];
        }

        $reactions = [];
        foreach ((array) ($document['reactions'] ?? []) as $reaction) {
            $when = (array) ($reaction['when'] ?? []);
            $emits = [];
            foreach ((array) ($reaction['emits'] ?? []) as $emit) {
                $emits[] = [
                    'boundedContext' => (string) ($emit['boundedContext'] ?? 'default'),
                    'aggregate' => (string) ($emit['aggregate'] ?? ''),
                    'command' => (string) ($emit['command'] ?? ''),
                ];
            }
            $reactions[] = [
                'event' => isset($when['timer']) ? null : $ref($when),
                'timer' => isset($when['timer']) ? (string) $when['timer'] : null,
                'rule' => (string) ($reaction['rule'] ?? '{}'),
                'setTimers' => array_map('strval', (array) ($reaction['setTimers'] ?? [])),
                'cancelTimers' => array_map('strval', (array) ($reaction['cancelTimers'] ?? [])),
                'emits' => $emits,
            ];
        }

        $endsWhen = [];
        foreach ((array) ($document['endsWhen'] ?? []) as $i => $end) {
            $endsWhen[] = ['name' => (string) ($end['name'] ?? 'end-' . $i), 'condition' => (string) ($end['condition'] ?? '')];
        }

        return new self(
            name: (string) $document['name'],
            feel: $feel,
            correlationField: (string) ($document['correlatedBy']['field'] ?? 'id'),
            state: Schema::fromArray((array) ($document['state'] ?? [])),
            startsWhen: array_map($ref, array_values((array) ($document['startsWhen'] ?? []))),
            endsWhen: $endsWhen,
            timers: $timers,
            reactions: $reactions,
            deliveryGuarantee: (string) ($document['deliveryGuarantee'] ?? 'at-least-once'),
            idempotencyOwner: (string) ($document['idempotency']['owner'] ?? 'self'),
        );
    }

    /** @return array{name: string, after: ?array{value: int, unit: string}, at: ?string}|null */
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
     * @return list<array{boundedContext: string, aggregate: string, event: string}>
     */
    public function feedEvents(): array
    {
        $out = [];
        foreach ([...$this->startsWhen, ...array_filter(array_column($this->reactions, 'event'))] as $ref) {
            $out[$ref['boundedContext'] . '/' . $ref['aggregate'] . '/' . $ref['event']] = $ref;
        }

        return array_values($out);
    }
}
