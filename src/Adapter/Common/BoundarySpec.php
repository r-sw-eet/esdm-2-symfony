<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Model\Boundary;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Support\Str;

/**
 * Compiles a dynamic consistency boundary (proposal 0007) into a store-agnostic PHP class: which
 * instances a new event touches, whether a stored event belongs to an instance, the selector as
 * EventQL and as contained documents, and the invariants. The two targets wrap it in their own write path.
 */
final class BoundarySpec
{
    /** @throws QuerySpecException on a rule of 0007's validation */
    public static function classSource(string $namespace, Boundary $boundary, Model $model): string
    {
        $keyNames = $boundary->keyNames();
        foreach ($keyNames as $key) {
            if (in_array($key, ['event', 'events', 'type', 'data'], true) || str_contains($key, '-')) {
                throw new QuerySpecException(sprintf('%s: the key %s cannot be named in FEEL', $boundary->name, $key), '0007-E3');
            }
        }

        $types = [];
        // each key's type is the type of the consulted event field it is compared with (0007 section 3)
        $keyTypes = [];
        $instances = [];
        $belongs = [];
        $eventQl = [];
        $contains = [];
        $seen = [];
        foreach ($boundary->consults as $consult) {
            if (isset($seen[$consult['event']])) {
                throw new QuerySpecException(sprintf('%s: two consults name the event %s', $boundary->name, $consult['event']), '0007-E4');
            }
            $seen[$consult['event']] = true;
            $aggregate = $model->aggregate($boundary->boundedContext, $consult['aggregate']);
            $event = $aggregate?->event($consult['event']);
            if ($event === null) {
                throw new QuerySpecException(sprintf('%s: %s/%s is not an event of the context %s', $boundary->name, $consult['aggregate'], $consult['event'], $boundary->boundedContext), '0007-E5');
            }
            $fields = array_map(static fn ($f): string => $f->name, $event->data->fields);
            try {
                $dnf = self::dnf(Feel::parse($consult['criteria']), $fields, $keyNames);
            } catch (FeelException $e) {
                throw new QuerySpecException(sprintf('%s: criteria of %s: %s', $boundary->name, $consult['event'], $e->getMessage()), '0007-E1');
            }
            $types[$event->type] = $consult['event'];

            $sets = [];
            $php = [];
            $ql = [];
            $docs = [];
            foreach ($dnf as $conjunction) {
                $doc = [];
                $set = [];
                $phpParts = [];
                $qlParts = [];
                foreach ($conjunction as [$field, $kind, $value]) {
                    $data = '($data[' . var_export(Str::camel($field), true) . '] ?? null)';
                    $path = 'e.data.payload.' . Str::camel($field);
                    $doc[] = var_export(Str::camel($field), true) . ' => ' . ($kind === 'key' ? '($keys[' . var_export($value, true) . '] ?? null)' : var_export($value, true));
                    if ($kind === 'key') {
                        $keyTypes[$value] = $event->data->field($field)?->jsonType ?? $keyTypes[$value] ?? null;
                        $set[] = var_export($value, true) . ' => ' . $data;
                        $phpParts[] = $data . ' === ($keys[' . var_export($value, true) . '] ?? null)';
                        $qlParts[] = "'" . $path . " == ' . self::quote(\$keys[" . var_export($value, true) . "] ?? null)";
                    } else {
                        $phpParts[] = $data . ' === ' . var_export($value, true);
                        $qlParts[] = var_export($path . ' == ', true) . ' . self::quote(' . var_export($value, true) . ')';
                    }
                }
                if (count(array_unique(array_map(static fn (array $c): string => $c[2], array_filter($conjunction, static fn (array $c): bool => $c[1] === 'key')))) === count($keyNames)) {
                    $sets[] = '[' . implode(', ', $set) . ']';
                }
                $docs[] = '[' . implode(', ', $doc) . ']';
                $php[] = '(' . implode(' && ', $phpParts) . ')';
                $ql[] = "'(' . " . implode(" . ' AND ' . ", $qlParts) . " . ')'";
            }
            $instances[] = '            ' . var_export($consult['event'], true) . ' => [' . implode(', ', $sets) . '],';
            $belongs[] = '            ' . var_export($consult['event'], true) . ' => ' . implode(' || ', $php) . ',';
            $contains[] = '            ' . var_export($event->type, true) . ' => [' . implode(', ', $docs) . '],';
            $eventQl[] = "'(e.type == ' . self::quote(" . var_export($event->type, true) . ") . ' AND (' . " . implode(" . ' OR ' . ", $ql) . " . '))'";
        }

        // a command bound to the boundary or guarded by it reads a key from its payload: a key no criteria types takes that field's type
        $bound = array_values(array_filter($model->aggregates(), static fn ($a): bool => $a->boundedContext === $boundary->boundedContext && $a->name === $boundary->name));
        $commands = [];
        foreach ($model->aggregates() as $aggregate) {
            foreach ($aggregate->commands as $command) {
                if (array_filter($command->publishes, static fn (string $e): bool => $boundary->consults($aggregate->name, $e) && $aggregate->boundedContext === $boundary->boundedContext) !== [] || in_array($aggregate, $bound, true)) {
                    $commands[] = $command;
                }
            }
        }
        foreach ($boundary->keys as $key) {
            foreach ($key['field'] === null ? [] : $commands as $command) {
                $keyTypes[$key['name']] ??= $command->data->field($key['field'])?->jsonType;
            }
        }
        foreach ($boundary->keys as $key) {
            if ($key['source'] !== 'command-payload' || $key['field'] === null) {
                continue;
            }
            foreach ($bound as $aggregate) {
                foreach ($aggregate->commands as $command) {
                    if (!$command->data->has($key['field'])) {
                        throw new QuerySpecException(sprintf('%s: the command %s lacks %s', $boundary->name, $command->name, $key['field']), '0007-E6');
                    }
                }
            }
        }

        $invariants = [];
        foreach ($boundary->invariants as $invariant) {
            try {
                $ast = Feel::parse($invariant['rule']);
                // a key typed string or boolean refuses arithmetic like a declared field (0002 amendment)
                foreach (Feel::arithmeticErrors($ast, array_filter($keyTypes, 'is_string')) as $error) {
                    throw new FeelException($error);
                }
                $compiled = Feel::compile($ast, static function (string $name) use ($keyNames, $boundary): string {
                    if ($name === 'events') {
                        return '$events';
                    }
                    if (in_array($name, $keyNames, true)) {
                        return '($keys[' . var_export($name, true) . '] ?? null)';
                    }

                    throw new FeelException(sprintf('"%s" is neither events nor a key of %s', $name, $boundary->name));
                });
            } catch (FeelException $e) {
                throw new QuerySpecException(sprintf('%s: invariant %s: %s', $boundary->name, $invariant['name'], $e->getMessage()), '0007-E2');
            }
            $invariants[] = '        if (!(' . $compiled['php'] . ')) {';
            $invariants[] = '            return ' . var_export($invariant['name'], true) . ';';
            $invariants[] = '        }';
        }

        $class = Str::studly($boundary->name) . 'Boundary';
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $namespace . ';',
            '',
            '/** Boundary `' . $boundary->name . '` (proposal 0007): its instances, its selector and its invariants. */',
            'final class ' . $class,
            '{',
            '    public const NAME = ' . var_export($boundary->name, true) . ';',
            '',
            '    /** Store type => event name of every consulted event. */',
            '    public const TYPES = ' . self::list($types) . ';',
            '',
            '    /**',
            '     * The instances one new event touches: one key set per comparison group of its criteria.',
            '     *',
            '     * @param array<string, mixed> $data',
            '     * @return list<array<string, mixed>>',
            '     */',
            '    public static function instances(string $event, array $data): array',
            '    {',
            '        return match ($event) {',
            ...$instances,
            '            default => [],',
            '        };',
            '    }',
            '',
            '    /**',
            '     * @param array<string, mixed> $data',
            '     * @param array<string, mixed> $keys',
            '     */',
            '    public static function belongs(string $event, array $data, array $keys): bool',
            '    {',
            '        return match ($event) {',
            ...$belongs,
            '            default => false,',
            '        };',
            '    }',
            '',
            '    /**',
            '     * The selector of one instance as an EventQL condition over `e`.',
            '     *',
            '     * @param array<string, mixed> $keys',
            '     */',
            '    public static function eventQl(array $keys): string',
            '    {',
            '        return ' . implode(" . ' OR ' . ", $eventQl) . ';',
            '    }',
            '',
            '    /**',
            '     * The selector of one instance for a store that matches documents: per store type, a stored event',
            '     * belongs when its data contains one of the documents. A store narrows with it; belongs() judges.',
            '     *',
            '     * @param array<string, mixed> $keys',
            '     * @return array<string, list<array<string, mixed>>>',
            '     */',
            '    public static function contains(array $keys): array',
            '    {',
            '        return [',
            ...$contains,
            '        ];',
            '    }',
            '',
            '    /**',
            '     * The first invariant that does not hold, or null.',
            '     *',
            '     * @param list<array{type: string, data: array<string, mixed>}> $events oldest first, the new ones included',
            '     * @param array<string, mixed> $keys',
            '     */',
            '    public static function violated(array $events, array $keys): ?string',
            '    {',
            ...$invariants,
            '',
            '        return null;',
            '    }',
            '',
            '    /** A key value is spliced into EventQL only when it cannot break out of its literal. */',
            '    private static function quote(mixed $value): string',
            '    {',
            '        if (is_int($value) || is_float($value)) {',
            '            return (string) $value;',
            '        }',
            '        if (is_bool($value)) {',
            "            return \$value ? 'true' : 'false';",
            '        }',
            <<<'PHP'
                    if (!is_string($value) || preg_match('/["\\\\\x00-\x1f]/', $value) === 1) {
            PHP,
            "            throw new \\InvalidArgumentException('a boundary key holds a value that cannot be quoted for EventQL');",
            '        }',
            '',
            "        return '\"' . \$value . '\"';",
            '    }',
            '}',
            '',
        ];

        return implode("\n", $lines);
    }

    /** @param array<string, string> $map */
    private static function list(array $map): string
    {
        $parts = [];
        foreach ($map as $k => $v) {
            $parts[] = var_export($k, true) . ' => ' . var_export($v, true);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * The criteria as a disjunction of conjunctions of `event.<field> = <key or literal>`.
     *
     * @param array<string, mixed> $node
     * @param list<string> $fields
     * @param list<string> $keys
     * @return list<list<array{0: string, 1: string, 2: mixed}>>
     */
    private static function dnf(array $node, array $fields, array $keys): array
    {
        if ($node['t'] === 'or') {
            return [...self::dnf($node['l'], $fields, $keys), ...self::dnf($node['r'], $fields, $keys)];
        }
        if ($node['t'] === 'and') {
            $out = [];
            foreach (self::dnf($node['l'], $fields, $keys) as $a) {
                foreach (self::dnf($node['r'], $fields, $keys) as $b) {
                    $out[] = [...$a, ...$b];
                }
            }

            return $out;
        }
        if ($node['t'] !== 'bin' || $node['op'] !== '=') {
            throw new FeelException('a criteria compares event.<field> = <key or literal>, joined by and/or');
        }
        $left = $node['l'];
        $right = $node['r'];
        if (($right['t'] ?? '') === 'path') {
            [$left, $right] = [$right, $left];
        }
        if (($left['t'] ?? '') !== 'path' || ($left['target']['t'] ?? '') !== 'id' || $left['target']['name'] !== 'event') {
            throw new FeelException('one side of a comparison is event.<field>');
        }
        $field = (string) $left['property'];
        if (!in_array($field, $fields, true)) {
            throw new FeelException(sprintf('event.%s is not a data property of the consulted event', $field));
        }
        if (($right['t'] ?? '') === 'id') {
            if (!in_array($right['name'], $keys, true)) {
                throw new FeelException(sprintf('"%s" is not a key of identifiedBy', $right['name']));
            }

            return [[[$field, 'key', (string) $right['name']]]];
        }
        if (in_array($right['t'] ?? '', ['str', 'num', 'bool'], true)) {
            return [[[$field, 'literal', $right['v']]]];
        }

        throw new FeelException('the other side of a comparison is a key or a literal');
    }
}
