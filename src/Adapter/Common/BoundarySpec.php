<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\Symfony\Types;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Rules\Boundaries as Rules;
use Esdm\Generator\Support\Str;

/**
 * A dynamic consistency boundary (proposal 0007) as a PHP class that knows no store: the events it consults, how they
 * are selected, and its invariants. The shared planner reads it.
 *
 * @phpstan-import-type Plan from Rules
 */
final class BoundarySpec
{
    /** @param Plan $plan */
    public static function classSource(string $namespace, array $plan): string
    {
        $boundary = $plan['boundary'];
        $types = $criteria = $fixed = [];
        foreach ($boundary->keys as $key) {
            if ($key['source'] === 'static') {
                $fixed[$key['name']] = $key['value'];
            }
        }
        foreach ($plan['consults'] as ['event' => $event, 'conjuncts' => $conjuncts]) {
            $types[$event->type] = $event->name;
            $criteria[] = '        ' . var_export($event->type, true) . ' => [';
            foreach ($conjuncts as $comparisons) {
                $criteria[] = '            ' . Types::phpLiteral(array_map(static fn (array $c): array => [Str::camel($c['field']), $c['key'], $c['literal']], $comparisons)) . ',';
            }
            $criteria[] = '        ],';
        }
        $invariants = [];
        foreach ($plan['invariants'] as ['name' => $name, 'node' => $node]) {
            $invariants[] = '        if (!' . self::rule($node) . ') {';
            $invariants[] = '            yield ' . var_export($name, true) . ';';
            $invariants[] = '        }';
        }

        return implode("\n", [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $namespace . ';',
            '',
            'use ' . explode('\\', $namespace)[0] . '\\Shared\\Feel\\Feel;',
            '',
            '/** Boundary `' . $boundary->name . '` (proposal 0007): its keys, the events it consults and its invariants. */',
            'final class ' . Str::studly($boundary->name) . 'Boundary',
            '{',
            '    public const NAME = ' . var_export($boundary->name, true) . ';',
            '',
            '    public const KEYS = ' . Types::phpLiteral($boundary->keyNames()) . ';',
            '',
            '    /** The keys with the same value in every instance. */',
            '    public const FIXED = ' . Types::phpLiteral($fixed) . ';',
            '',
            '    /** Store type => event name of every consulted event. */',
            '    public const TYPES = ' . Types::phpLiteral($types) . ';',
            '',
            '    /** Which events belong to an instance: per store type groups of comparisons, each a field with a key or with a literal. */',
            '    public const CRITERIA = [',
            ...$criteria,
            '    ];',
            '',
            '    /**',
            '     * The invariants that are not true, in the order of the model.',
            '     *',
            '     * @param list<array{type: string, data: array<string, mixed>}> $events oldest first, the new ones included',
            '     * @param array<string, mixed> $keys',
            '     * @return \\Generator<int, string>',
            '     */',
            '    public static function broken(array $events, array $keys): \\Generator',
            '    {',
            ...($invariants === [] ? ['        yield from [];'] : $invariants),
            '    }',
            '}',
            '',
        ]);
    }

    /**
     * An invariant over `events` (items `{ type, data }`) and the keys of the boundary, as PHP.
     *
     * @param array<string, mixed> $ast
     */
    public static function rule(array $ast): string
    {
        return Feel::predicate($ast, static fn (string $name): string => $name === 'events' ? '$events' : '($keys[' . var_export($name, true) . '] ?? null)');
    }
}
