<?php

declare(strict_types=1);

namespace Esdm\Generator\Feel;

use App\Shared\Feel\Feel as Runtime;

/**
 * The model-aware gate of proposal 0002: every name exists, the types fit, and the result is what the place asks for.
 * It also tells each filter the properties of its items, so an expression is checked before it is compiled.
 */
final class Checker
{
    private const ARITHMETIC = ['+', '-', '*', '/'];
    private const ORDER = ['<', '<=', '>', '>='];

    private const ARITY = [
        'today' => 0, 'now' => 0, 'date' => 1, 'duration' => 1, 'starts with' => 2, 'ends with' => 2,
        'contains' => 2, 'list contains' => 2, 'count' => 1, 'sum' => 1,
    ];

    /** @var list<string> */
    private array $errors = [];

    /**
     * @param array<string, mixed> $ast
     * @param array<string, array<string, mixed>> $scope
     * @param string|array<string, mixed> $wanted `value`, `predicate` or the type of the field the result fills
     * @return list<string> the findings (empty = valid)
     */
    public static function check(array &$ast, array $scope, string|array $wanted = 'value'): array
    {
        $check = new self();
        $type = $check->type($ast, $scope);
        if ($check->errors !== []) {
            return $check->errors;
        }
        if ($wanted === 'predicate') {
            if (!in_array($type['is'], ['boolean', 'any'], true)) {
                return ['the rule gives ' . ($type['is'] === 'null' ? 'null' : Type::article($type)) . ', not a boolean'];
            }
        } elseif ($wanted === 'value') {
            if ($type['is'] === 'duration') {
                return ['a duration alone is no value'];
            }
        } elseif (is_array($wanted)) {
            $check->fills($type, $wanted, $ast);
        }

        return $check->errors;
    }

    /** @return array<string, mixed> */
    private function fail(string $message): array
    {
        $this->errors[] = $message;

        return Type::ANY;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $scope
     * @return array<string, mixed>
     */
    private function type(array &$node, array $scope): array
    {
        switch ($node['t']) {
            case 'str':
                return ['is' => 'string', 'values' => [$node['v']], 'literal' => true];
            case 'num':
                return ['is' => 'number', 'whole' => floor((float) $node['v']) === (float) $node['v'], 'values' => [$node['v']], 'literal' => true];
            case 'bool':
                return Type::BOOLEAN;
            case 'null':
                return Type::NULL;
            case 'id':
                return $scope[$node['name']] ?? $scope['*'] ?? $this->fail(sprintf('unknown field "%s"', $node['name']));
            case 'path':
                return $this->path($node, $scope);
            case 'or':
            case 'and':
                $this->boolean($node['l'], $scope, sprintf('a side of "%s"', $node['t']));
                $this->boolean($node['r'], $scope, sprintf('a side of "%s"', $node['t']));

                return Type::BOOLEAN;
            case 'not':
                $this->boolean($node['e'], $scope, 'the argument of not()');

                return Type::BOOLEAN;
            case 'neg':
                return $this->number($node['e'], $scope) ?? Type::ANY;
            case 'cond':
                $this->boolean($node['c'], $scope, 'the condition of "if"');

                return Type::merged($this->type($node['a'], $scope), $this->type($node['b'], $scope));
            case 'quant':
                $item = $this->list($node['collection'], $scope, $node['every'] ? '"every"' : '"some"');
                $this->boolean($node['predicate'], [$node['variable'] => $item] + $scope, 'the condition after "satisfies"');

                return Type::BOOLEAN;
            case 'filter':
                $item = $this->list($node['target'], $scope, 'a filter');
                $properties = $item['is'] === 'object' ? $item['of'] ?? [] : [];
                $node['names'] = array_map(strval(...), array_keys($properties));
                $this->boolean($node['cond'], ['item' => $item] + $properties + $scope, 'the condition of a filter');

                return ['is' => 'list', 'item' => $item];
            case 'in':
                $value = $this->type($node['e'], $scope);
                $types = [$value];
                foreach ($node['list'] as &$item) {
                    $types[] = $type = $this->type($item, $scope);
                    $this->equal($node['e'], $value, $item, $type);
                }
                self::mark($node, $types);

                return Type::BOOLEAN;
            case 'call':
                return $this->call($node, $scope);
            case 'bin':
                return $this->binary($node, $scope);
        }

        return $this->fail('a context is no value here');
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $scope
     */
    private function boolean(array &$node, array $scope, string $what): void
    {
        $type = $this->type($node, $scope);
        if (!Type::open($type) && $type['is'] !== 'boolean') {
            $this->fail(sprintf('%s is %s, not a boolean', $what, Type::article($type)));
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $scope
     * @return array<string, mixed>
     */
    private function path(array &$node, array $scope): array
    {
        $target = $this->type($node['target'], $scope);
        if (Type::open($target)) {
            return Type::ANY;
        }
        if ($target['is'] !== 'object') {
            return $this->fail(sprintf('unknown field "%s": %s is %s, not an object', $node['property'], self::told($node['target']), Type::article($target)));
        }

        return $target['of'] === null
            ? Type::ANY
            : $target['of'][$node['property']] ?? $this->fail(sprintf('unknown field "%s" in %s', $node['property'], self::told($node)));
    }

    /**
     * The item type of a list; what is no list is an error.
     *
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $scope
     * @return array<string, mixed>
     */
    private function list(array &$node, array $scope, string $what): array
    {
        $type = $this->type($node, $scope);
        if ($type['is'] === 'list') {
            return $type['item'];
        }

        return Type::open($type) ? Type::ANY : $this->fail(sprintf('%s needs a list, %s is %s', $what, self::told($node), Type::article($type)));
    }

    /**
     * An operand of arithmetic; null after an error.
     *
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $scope
     * @return array<string, mixed>|null
     */
    private function number(array &$node, array $scope): ?array
    {
        $before = count($this->errors);
        $type = $this->type($node, $scope);
        if ($type['is'] === 'number') {
            return $type;
        }
        if (Type::open($type)) {
            return count($this->errors) === $before ? ['is' => 'number'] : null;
        }
        $this->fail(self::isName($node)
            ? sprintf('arithmetic on the %s field %s', $type['is'], self::told($node))
            : sprintf('arithmetic on a %s %s', $type['is'], in_array($node['t'], ['str', 'bool'], true) ? 'literal' : 'value'));

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $scope
     * @return array<string, mixed>
     */
    private function binary(array &$node, array $scope): array
    {
        $op = $node['op'];
        if (!in_array($op, self::ARITHMETIC, true)) {
            $l = $this->type($node['l'], $scope);
            $r = $this->type($node['r'], $scope);
            self::mark($node, [$l, $r]);
            if (!$this->equal($node['l'], $l, $node['r'], $r, $op)) {
                return Type::ANY;
            }
            if (in_array($op, self::ORDER, true) && array_intersect([$l['is'], $r['is']], ['boolean', 'list', 'object']) !== []) {
                $this->fail(sprintf('"%s" has no order between a %s and a %s', $op, $l['is'], $r['is']));
            }

            return Type::BOOLEAN;
        }
        if (($node['r']['fn'] ?? '') === 'duration') {
            $value = $this->type($node['l'], $scope);
            $this->type($node['r'], $scope);
            if ($op !== '+' && $op !== '-') {
                return $this->fail('arithmetic on a duration: only a date plus or minus a duration is known');
            }
            if (!Type::open($value) && !($value['is'] === 'string' && ($value['time'] ?? false)) && !self::isLiteralDate($value)) {
                return $this->fail(sprintf('arithmetic on a date: %s is %s without the format date or date-time', self::told($node['l']), Type::article($value)));
            }

            return ['is' => 'string', 'time' => $value['time'] ?? null];
        }
        $l = $this->number($node['l'], $scope);
        $r = $this->number($node['r'], $scope);
        if ($op === '/' && $node['r']['t'] === 'num' && (float) $node['r']['v'] === 0.0) {
            return $this->fail('division by a literal zero');
        }
        if ($l === null || $r === null) {
            return Type::ANY;
        }

        return ['is' => 'number', 'whole' => $op === '/' ? false : Type::whole($l, $r)];
    }

    /**
     * Whether two values can be equal at all: the same type, a declared value, a date with a date.
     *
     * @param array<string, mixed> $left
     * @param array<string, mixed> $l
     * @param array<string, mixed> $right
     * @param array<string, mixed> $r
     */
    private function equal(array $left, array $l, array $right, array $r, string $op = '='): bool
    {
        if (Type::open($l) || Type::open($r)) {
            return true;
        }
        if ($l['is'] === 'duration' || $r['is'] === 'duration' || $l['is'] !== $r['is']) {
            $this->fail(sprintf('%s is %s and %s is %s, they do not compare', self::told($left), Type::article($l), self::told($right), Type::article($r)));

            return false;
        }
        foreach ([[$left, $l, $right, $r], [$right, $r, $left, $l]] as [$a, $at, $b, $bt]) {
            if ($at['is'] === 'string' && ($at['time'] ?? false) && !self::isName($a) && !($bt['time'] ?? false) && !self::isLiteralDate($bt) && !self::isTimeText($bt)) {
                $this->fail(sprintf('%s is compared with a date, but has not the format date or date-time', self::told($b)));

                return false;
            }
        }
        if (in_array($op, self::ORDER, true)) {
            return true;
        }
        foreach ([[$l, $right, $r], [$r, $left, $l]] as [$known, $b, $value]) {
            if (isset($known['values']) && !($known['literal'] ?? false) && ($value['literal'] ?? false) && !self::holds($known['values'], $value['values'][0])) {
                $this->fail(sprintf('%s is none of the declared values (%s)', self::told($b), self::words($known['values'])));

                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $scope
     * @return array<string, mixed>
     */
    private function call(array &$node, array $scope): array
    {
        $fn = $node['fn'];
        $types = [];
        if ($fn !== 'count' && $fn !== 'sum') {
            foreach ($node['args'] as &$argument) {
                $types[] = $this->type($argument, $scope);
            }
            unset($argument);
        }
        $arity = self::ARITY[$fn];
        if ($arity !== count($node['args'])) {
            return $this->fail(sprintf('%s takes %d argument%s, got %d', $fn, $arity, $arity === 1 ? '' : 's', count($node['args'])));
        }
        switch ($fn) {
            case 'today':
                return ['is' => 'string', 'time' => 'date'];
            case 'now':
                return ['is' => 'string', 'time' => 'date-time'];
            case 'date':
                $this->text($node, $types, 0);
                $argument = $node['args'][0];
                if ($argument['t'] === 'str' && Runtime::date($argument['v']) === null) {
                    $this->fail(sprintf('date("%s") is no existing day', $argument['v']));
                }

                return ['is' => 'string', 'time' => 'date'];
            case 'duration':
                try {
                    Feel::durationDays($node['args'][0]);
                } catch (FeelException $e) {
                    $this->fail($e->getMessage());
                }

                return ['is' => 'duration'];
            case 'count':
                $this->list($node['args'][0], $scope, 'count()');

                return ['is' => 'number', 'whole' => true];
            case 'sum':
                $item = $this->list($node['args'][0], $scope, 'sum()');
                if (!Type::open($item) && $item['is'] !== 'number') {
                    $this->fail(sprintf('sum() needs a list of numbers, %s is a list of %s items', self::told($node['args'][0]), $item['is']));
                }

                return ['is' => 'number', 'whole' => $item['whole'] ?? null];
            case 'list contains':
                if ($types[0]['is'] === 'list') {
                    $this->equal($node['args'][0], $types[0]['item'], $node['args'][1], $types[1]);
                    self::mark($node, [$types[0]['item'], $types[1]]);
                } elseif (!Type::open($types[0])) {
                    $this->fail(sprintf('list contains() needs a list, %s is %s', self::told($node['args'][0]), Type::article($types[0])));
                }

                return Type::BOOLEAN;
            default:
                $this->text($node, $types, 0);
                $this->text($node, $types, 1);

                return Type::BOOLEAN;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param list<array<string, mixed>> $types
     */
    private function text(array $node, array $types, int $i): void
    {
        if (!Type::open($types[$i]) && $types[$i]['is'] !== 'string') {
            $this->fail(sprintf('%s() needs a text, %s is %s', $node['fn'], self::told($node['args'][$i]), Type::article($types[$i])));
        }
    }

    /**
     * @param array<string, mixed> $type
     * @param array<string, mixed> $wanted
     * @param array<string, mixed> $node
     */
    private function fills(array $type, array $wanted, array $node): void
    {
        if (Type::open($type) || Type::open($wanted)) {
            return;
        }
        if ($type['is'] !== $wanted['is']) {
            $this->fail(sprintf('%s is %s, the field is %s', self::told($node), Type::article($type), Type::article($wanted)));

            return;
        }
        $inner = Type::mismatch($type, $wanted);
        if ($inner !== null) {
            $this->fail(sprintf('%s %s, as the field is', self::told($node), $inner));
        }
        if ($type['is'] === 'number' && ($wanted['whole'] ?? null) === true && ($type['whole'] ?? null) === false) {
            $this->fail('a division or a fraction cannot fill an integer field');
        }
        foreach (isset($wanted['values']) ? $type['values'] ?? [] : [] as $value) {
            if (!self::holds($wanted['values'], $value)) {
                $this->fail(sprintf('"%s" is none of the declared values (%s)', self::words([$value]), self::words($wanted['values'])));

                return;
            }
        }
    }

    /**
     * A comparison of which one side is declared as a date or a date-time compares instants.
     *
     * @param array<string, mixed> $node
     * @param list<array<string, mixed>> $types
     */
    private static function mark(array &$node, array $types): void
    {
        $node['time'] = ($node['time'] ?? false) || array_filter($types, static fn (array $t): bool => ($t['time'] ?? null) !== null) !== [];
    }

    /**
     * The text of a name or a path, else what the expression is.
     *
     * @param array<string, mixed> $node
     */
    private static function told(array $node): string
    {
        switch ($node['t']) {
            case 'id':
                return '"' . $node['name'] . '"';
            case 'path':
                $target = self::told($node['target']);

                return str_ends_with($target, '"') ? substr($target, 0, -1) . '.' . $node['property'] . '"' : '"' . $node['property'] . '"';
            case 'str':
                return 'the text "' . $node['v'] . '"';
            case 'num':
            case 'bool':
                return self::words([$node['v']]);
            case 'call':
                return $node['fn'] . '()';
            default:
                return 'the expression';
        }
    }

    /** @param array<string, mixed> $node */
    private static function isName(array $node): bool
    {
        return $node['t'] === 'id' || $node['t'] === 'path';
    }

    /** @param array<string, mixed> $type */
    private static function isLiteralDate(array $type): bool
    {
        return $type['is'] === 'string' && ($type['literal'] ?? false) && Runtime::date($type['values'][0]) !== null;
    }

    /** @param array<string, mixed> $type */
    private static function isTimeText(array $type): bool
    {
        return ($type['literal'] ?? false) && preg_match('/^\d{4}-\d\d-\d\dT/', (string) $type['values'][0]) === 1;
    }

    /** @param list<mixed> $values */
    private static function holds(array $values, mixed $value): bool
    {
        return Runtime::within($value, $values);
    }

    /** @param list<mixed> $values */
    private static function words(array $values): string
    {
        return implode(', ', array_map(static fn (mixed $v): string => is_string($v) ? $v : (string) json_encode($v), $values));
    }
}
