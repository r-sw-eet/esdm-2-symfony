<?php

declare(strict_types=1);

namespace Esdm\Generator\Feel;

use Esdm\Generator\Model\Aggregate;

/**
 * FEEL (proposal 0002) at generation time: parse, check against the types of the model, and compile to PHP.
 * Every site compiles to calls of the one runtime class `Shared\Feel\Feel` of the app, written `Feel::<function>`.
 */
final class Feel
{
    private const PREFIX = '/^\s*feel:\s+/';

    private const OPERATORS = [
        '=' => 'eq', '!=' => 'ne', '<' => 'lt', '<=' => 'le', '>' => 'gt', '>=' => 'ge',
        '+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div',
    ];

    private const FUNCTIONS = [
        'today' => 'today', 'now' => 'now', 'date' => 'date', 'count' => 'count', 'sum' => 'sum',
        'starts with' => 'startsWith', 'ends with' => 'endsWith', 'contains' => 'contains', 'list contains' => 'listContains',
    ];

    /** @return array<string, mixed> */
    public static function parse(string $source): array
    {
        return Parser::parse($source);
    }

    /**
     * A context literal whose values are expressions, or contexts again: the rule of a process manager and the
     * payload of an inbound route.
     *
     * @return array<string, array<string, mixed>> key => value AST
     */
    public static function parseContext(string $source): array
    {
        $ast = Parser::parse($source, true);
        if ($ast['t'] !== 'ctx') {
            throw new FeelException('not a FEEL context literal');
        }

        return $ast['entries'];
    }

    /**
     * The names a guard may use: the fields of the aggregate state and `status`, one of the states of the machine.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function stateScope(Aggregate $aggregate): array
    {
        $machine = $aggregate->stateMachine;

        return ($machine === null ? [] : ['status' => ['is' => 'string', 'values' => $machine->stateNames()]]) + Type::scopeOf($aggregate->state);
    }

    /**
     * Parse and check in one step; the AST is null when the text does not parse.
     *
     * @param array<string, array<string, mixed>> $scope
     * @param string|array<string, mixed> $wanted
     * @return array{0: array<string, mixed>|null, 1: list<string>}
     */
    public static function read(string $source, array $scope, string|array $wanted = 'value'): array
    {
        try {
            $ast = self::parse($source);
        } catch (FeelException $e) {
            return [null, [$e->getMessage()]];
        }
        $errors = Checker::check($ast, $scope, $wanted);

        return [$ast, $errors];
    }

    /**
     * An expression as PHP; a filter must have gone through the checker, which tells it the properties of its items.
     *
     * @param array<string, mixed> $node
     * @param \Closure(string): string $scope what a name is in the emitted code; it throws for a name that is nothing there
     */
    public static function compile(array $node, \Closure $scope, int $depth = 0): string
    {
        $c = static fn (array $n): string => self::compile($n, $scope, $depth);

        switch ($node['t']) {
            case 'or':
            case 'and':
                return 'Feel::' . $node['t'] . '(' . $c($node['l']) . ', ' . $c($node['r']) . ')';
            case 'not':
            case 'neg':
                return 'Feel::' . $node['t'] . '(' . $c($node['e']) . ')';
            case 'bin':
                if (in_array($node['op'], ['+', '-'], true) && ($node['r']['fn'] ?? '') === 'duration') {
                    return 'Feel::shift(' . $c($node['l']) . ', ' . ($node['op'] === '+' ? '' : '-') . $c($node['r']) . ')';
                }

                return 'Feel::' . self::OPERATORS[$node['op']] . (($node['time'] ?? false) ? 'Time' : '') . '(' . $c($node['l']) . ', ' . $c($node['r']) . ')';
            case 'in':
                return 'Feel::within(' . $c($node['e']) . ', [' . implode(', ', array_map($c, $node['list'])) . ']' . (($node['time'] ?? false) ? ', Feel::eqTime(...)' : '') . ')';
            case 'path':
                return 'Feel::path(' . $c($node['target']) . ', ' . var_export($node['property'], true) . ')';
            case 'quant':
                // the underscore keeps a variable apart from the variables of the method around it
                $variable = '$_' . $node['variable'];
                $inner = self::within($scope, [$node['variable'] => $variable]);

                return 'Feel::' . ($node['every'] ? 'every' : 'some') . '(' . $c($node['collection']) . ', fn (mixed ' . $variable . '): mixed => '
                    . self::compile($node['predicate'], $inner, $depth) . ')';
            case 'filter':
                $item = '$item' . $depth;
                $names = [];
                foreach ($node['names'] ?? throw new \LogicException('a filter is checked before it is compiled') as $name) {
                    $names[$name] = 'Feel::path(' . $item . ', ' . var_export($name, true) . ')';
                }

                return 'Feel::filter(' . $c($node['target']) . ', fn (mixed ' . $item . '): mixed => '
                    . self::compile($node['cond'], self::within($scope, ['item' => $item] + $names), $depth + 1) . ')';
            case 'id':
                return $scope($node['name']);
            case 'str':
            case 'num':
            case 'bool':
                return var_export($node['v'], true);
            case 'null':
                return 'null';
            case 'cond':
                return '(Feel::holds(' . $c($node['c']) . ') ? ' . $c($node['a']) . ' : ' . $c($node['b']) . ')';
            case 'call':
                return $node['fn'] === 'duration'
                    ? (string) self::durationDays($node['args'][0])
                    : 'Feel::' . self::FUNCTIONS[$node['fn']] . '(' . implode(', ', array_map($c, $node['args'])) . (($node['time'] ?? false) ? ', Feel::eqTime(...)' : '') . ')';
        }

        throw new FeelException(sprintf('a %s is no value here', $node['t'] === 'ctx' ? 'context' : $node['t']));
    }

    /**
     * A guard, an invariant or a condition: null counts as false.
     *
     * @param array<string, mixed> $node
     * @param \Closure(string): string $scope
     */
    public static function predicate(array $node, \Closure $scope): string
    {
        return 'Feel::holds(' . self::compile($node, $scope) . ')';
    }

    /** A `feel: ` prefix marks one rule of a document that is not declared as FEEL. */
    public static function hasPrefix(string $rule): bool
    {
        return preg_match(self::PREFIX, $rule) === 1;
    }

    public static function withoutPrefix(string $rule): string
    {
        return (string) preg_replace(self::PREFIX, '', $rule);
    }

    /**
     * Whether the expression reads the clock: what it says changes without any event.
     *
     * @param array<mixed> $node
     */
    public static function readsClock(array $node): bool
    {
        return (($node['t'] ?? null) === 'call' && in_array($node['fn'], ['today', 'now'], true))
            || array_filter($node, static fn (mixed $part): bool => is_array($part) && self::readsClock($part)) !== [];
    }

    /**
     * The codes of 0002: E1 the text, E2 a name, E3 the types, E4 a predicate that gives no boolean.
     *
     * @param array<string, mixed>|null $node
     */
    public static function code(?array $node, string $error): string
    {
        return '0002 ' . match (true) {
            $node === null || preg_match('/takes \d|takes a literal|no existing day|literal zero/', $error) === 1 => 'E1',
            str_starts_with($error, 'unknown field') => 'E2',
            str_starts_with($error, 'the rule gives') => 'E4',
            default => 'E3',
        };
    }

    /**
     * Whole days of a duration literal; months and years have no fixed length, so there are none here.
     *
     * @param array<string, mixed> $node
     */
    public static function durationDays(array $node): int
    {
        if ($node['t'] !== 'str' || preg_match('/^P(\d{1,9})([DW])$/D', $node['v'], $m) !== 1) {
            throw new FeelException('duration() takes a literal of the form P<n>D or P<n>W');
        }

        return (int) $m[1] * ($m[2] === 'W' ? 7 : 1);
    }

    /**
     * @param \Closure(string): string $scope
     * @param array<string, string> $names
     * @return \Closure(string): string
     */
    private static function within(\Closure $scope, array $names): \Closure
    {
        return static fn (string $name): string => $names[$name] ?? $scope($name);
    }
}
