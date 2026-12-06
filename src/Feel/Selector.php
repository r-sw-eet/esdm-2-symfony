<?php

declare(strict_types=1);

namespace Esdm\Generator\Feel;

/**
 * The FEEL selector of proposal 0008 §2: a boolean expression over `row.<field>` and the query's
 * parameters, compiled to PHP that the emitted query engine evaluates per row.
 */
final class Selector
{
    private const COMPARISONS = ['=', '!=', '<', '<=', '>', '>='];

    /**
     * @param list<string> $rowFields read-model fields `row.<field>` may name
     * @param list<string> $parameters query parameters the rule may name
     * @param \Closure(string): string $column maps a read-model field to its row key
     * @return array{php: string, params: list<string>, fields: list<string>}
     */
    public static function compile(string $rule, array $rowFields, array $parameters, \Closure $column, string $engine = 'QueryEngine'): array
    {
        $ast = Feel::parse($rule);
        $refs = ['params' => [], 'fields' => []];
        $php = self::emit($ast, $rowFields, $parameters, $column, $engine, [], $refs, true);

        return [
            'php' => $php,
            'params' => array_values(array_unique($refs['params'])),
            'fields' => array_values(array_unique($refs['fields'])),
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param list<string> $rowFields
     * @param list<string> $parameters
     * @param list<string> $locals
     * @param array{params: list<string>, fields: list<string>} $refs
     */
    private static function emit(array $node, array $rowFields, array $parameters, \Closure $column, string $engine, array $locals, array &$refs, bool $boolean): string
    {
        // a plain closure, since the references must reach $refs (an arrow function copies it)
        $recurse = static function (array $n, bool $b = false, array $l = []) use ($rowFields, $parameters, $column, $engine, $locals, &$refs): string {
            return self::emit($n, $rowFields, $parameters, $column, $engine, $l === [] ? $locals : $l, $refs, $b);
        };

        switch ($node['t']) {
            case 'or':
            case 'and':
                self::expectBoolean($boolean, $node['t']);

                return '(' . $recurse($node['l'], true) . ($node['t'] === 'or' ? ' || ' : ' && ') . $recurse($node['r'], true) . ')';
            case 'not':
                self::expectBoolean($boolean, 'not');

                return '!(' . $recurse($node['e'], true) . ')';
            case 'bin':
                if (!in_array($node['op'], self::COMPARISONS, true)) {
                    throw new FeelException(sprintf('"%s" is not allowed in a selector (no arithmetic)', $node['op']));
                }
                self::expectBoolean($boolean, 'a comparison');
                $left = $recurse($node['l']);
                $right = $recurse($node['r']);

                return match ($node['op']) {
                    '=' => $engine . '::eq(' . $left . ', ' . $right . ')',
                    '!=' => '!' . $engine . '::eq(' . $left . ', ' . $right . ')',
                    default => $engine . '::compare(' . $left . ', ' . $right . ', ' . var_export($node['op'], true) . ')',
                };
            case 'call':
                if ($node['fn'] !== 'list contains') {
                    throw new FeelException(sprintf('the function "%s" is not allowed in a selector', $node['fn']));
                }
                self::expectBoolean($boolean, 'list contains');

                return $engine . '::contains(' . $recurse($node['args'][0]) . ', ' . $recurse($node['args'][1]) . ')';
            case 'quant':
                if ($node['every']) {
                    throw new FeelException('only "some ... satisfies" is allowed in a selector');
                }
                self::expectBoolean($boolean, 'some');
                $variable = (string) $node['variable'];
                $collection = $recurse($node['collection']);
                $predicate = $recurse($node['predicate'], true, [...$locals, $variable]);

                return $engine . '::some(' . $collection . ', fn ($v_' . $variable . '): bool => ' . $predicate . ')';
            case 'path':
                if (($node['target']['t'] ?? '') !== 'id' || $node['target']['name'] !== 'row') {
                    throw new FeelException('a path in a selector is row.<field>, nothing deeper');
                }
                $field = (string) $node['property'];
                if (!in_array($field, $rowFields, true)) {
                    throw new FeelException(sprintf('row.%s is not a field of the read model', $field));
                }
                $refs['fields'][] = $field;

                return '($row[' . var_export($column($field), true) . '] ?? null)';
            case 'id':
                $name = (string) $node['name'];
                if (in_array($name, $locals, true)) {
                    return '$v_' . $name;
                }
                if (!in_array($name, $parameters, true)) {
                    throw new FeelException(sprintf('"%s" is neither row nor a parameter of the query', $name));
                }
                $refs['params'][] = $name;

                return '($p[' . var_export($name, true) . '] ?? null)';
            case 'str':
            case 'num':
                return var_export($node['v'], true);
            case 'bool':
                return $node['v'] ? 'true' : 'false';
            case 'null':
                return 'null';
        }

        throw new FeelException(sprintf('"%s" is not allowed in a selector', $node['t']));
    }

    private static function expectBoolean(bool $boolean, string $what): void
    {
        if (!$boolean) {
            throw new FeelException(sprintf('%s yields a boolean, not a value', $what));
        }
    }
}
