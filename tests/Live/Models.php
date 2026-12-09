<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

/** Models a test writes itself, as documents of one domain `lab` with one context `work`. */
final class Models
{
    private const CORE = 'schema.esdm.io/core/v1';
    public const TEXT = ['type' => 'string'];

    /** @param array<string, mixed> ...$documents @return string the model as one file; JSON is YAML */
    public static function of(array ...$documents): string
    {
        $all = [
            ['apiVersion' => self::CORE, 'kind' => 'domain', 'name' => 'lab'],
            ['apiVersion' => self::CORE, 'kind' => 'bounded-context', 'name' => 'work', 'scope' => ['domain' => 'lab']],
            ...$documents,
        ];

        return implode("\n---\n", array_map(static fn (array $d): string => json_encode($d, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $all)) . "\n";
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public static function aggregate(string $name, array $fields = []): array
    {
        return [
            'apiVersion' => self::CORE, 'kind' => 'aggregate', 'name' => $name,
            'scope' => ['domain' => 'lab', 'boundedContext' => 'work'],
            'identifiedBy' => ['source' => 'state', 'field' => 'id'],
            'state' => self::object(['id' => self::TEXT] + $fields, ['id']),
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, string> $annotations
     * @return array<string, mixed>
     */
    public static function event(string $of, string $name, array $fields = [], array $annotations = []): array
    {
        return self::ofAggregate('event', $of, $name, $fields, $annotations);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, string> $annotations
     * @return array<string, mixed>
     */
    public static function command(string $of, string $name, string $publishes, array $fields = [], array $annotations = []): array
    {
        return self::ofAggregate('command', $of, $name, $fields, $annotations) + ['publishes' => [$publishes]];
    }

    /** @param array<string, mixed> $rest @return array<string, mixed> */
    public static function at(string $aggregate, array $rest): array
    {
        return ['boundedContext' => 'work', 'aggregate' => $aggregate] + $rest;
    }

    /**
     * @param array<string, mixed> $columns
     * @param list<array{0: string, 1: string}> $projections aggregate and event
     * @param list<string>|null $required every column unless told
     * @return array<string, mixed>
     */
    public static function readModel(string $name, array $columns, array $projections, ?array $required = null): array
    {
        return [
            'apiVersion' => self::CORE, 'kind' => 'read-model', 'name' => $name,
            'scope' => ['domain' => 'lab', 'boundedContext' => 'work'],
            'paradigm' => 'tabular',
            'schema' => self::object($columns, $required ?? array_keys($columns)),
            'projections' => array_map(static fn (array $p): array => self::at($p[0], ['event' => $p[1], 'rule' => 'Keep the row.']), $projections),
        ];
    }

    /**
     * @param array<string, mixed> $on
     * @param array<string, mixed> $send
     * @param array<string, string> $annotations
     * @return array<string, mixed>
     */
    public static function policy(string $name, array $on, array $send, array $annotations = []): array
    {
        return ['apiVersion' => self::CORE, 'kind' => 'policy', 'name' => $name] + self::annotated($annotations) + [
            'scope' => ['domain' => 'lab'],
            'deliveryGuarantee' => 'at-least-once',
            'idempotency' => ['owner' => 'self', 'strategy' => 'The causation id of the command.'],
            'handles' => [$on],
            'emits' => [$send],
        ];
    }

    /**
     * A process manager that starts with the event it reacts to.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $on
     * @param list<array<string, mixed>> $emits
     * @return array<string, mixed>
     */
    public static function manager(string $name, array $state, array $on, string $rule, string $ends, array $emits = []): array
    {
        return ['apiVersion' => self::CORE, 'kind' => 'process-manager', 'name' => $name] + self::annotated(['lang' => 'feel']) + [
            'scope' => ['domain' => 'lab'],
            'deliveryGuarantee' => 'at-least-once',
            'idempotency' => ['owner' => 'self', 'strategy' => 'The position of the event.'],
            'correlatedBy' => ['source' => 'event-field', 'field' => 'id'],
            'state' => ['type' => 'object', 'properties' => ['id' => self::TEXT] + $state],
            'startsWhen' => [$on],
            'endsWhen' => [['name' => 'over', 'condition' => $ends]],
            'reactions' => [['when' => $on] + ($emits === [] ? [] : ['emits' => $emits]) + ['rule' => $rule]],
        ];
    }

    /** @param array<string, mixed> $properties @param list<string> $required @return array<string, mixed> */
    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => array_map(static fn (array $p): array|\stdClass => $p === [] ? new \stdClass() : $p, $properties), 'required' => $required];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, string> $annotations
     * @return array<string, mixed>
     */
    private static function ofAggregate(string $kind, string $of, string $name, array $fields, array $annotations): array
    {
        return ['apiVersion' => self::CORE, 'kind' => $kind, 'name' => $name] + self::annotated($annotations) + [
            'scope' => ['domain' => 'lab', 'boundedContext' => 'work', 'aggregate' => $of],
            'data' => self::object(['id' => self::TEXT] + $fields, ['id']),
        ];
    }

    /** @param array<string, string> $annotations @return array<string, mixed> */
    private static function annotated(array $annotations): array
    {
        $named = [];
        foreach ($annotations as $name => $value) {
            $named['esdm-extensions.io/' . $name] = $value;
        }

        return $named === [] ? [] : ['metadata' => ['annotations' => $named]];
    }
}
