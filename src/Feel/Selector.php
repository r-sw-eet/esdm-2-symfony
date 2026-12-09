<?php

declare(strict_types=1);

namespace Esdm\Generator\Feel;

use Esdm\Generator\Support\Str;

/**
 * The FEEL selector of proposal 0008 section 2: a boolean expression over `row.<field>` and the parameters of the
 * query, compiled to a filter of the read store. It knows less than a rule of 0002.
 */
final class Selector
{
    private const STORE = ['=' => '$eq', '!=' => '$ne', '<' => '$lt', '<=' => '$lte', '>' => '$gt', '>=' => '$gte'];
    private const NEGATED = ['=' => '!=', '!=' => '=', '<' => '>=', '<=' => '>', '>' => '<=', '>=' => '<'];
    private const FLIPPED = ['=' => '=', '!=' => '!=', '<' => '>', '<=' => '>=', '>' => '<', '>=' => '<='];

    /** @var list<string> */
    private array $params = [];

    /** @var array<string, bool> by field, whether a comparison with it is an equality */
    private array $compared = [];

    /**
     * @param list<string> $rowFields
     * @param list<string> $parameters
     */
    private function __construct(private readonly array $rowFields, private readonly array $parameters)
    {
    }

    /**
     * @param list<string> $rowFields read-model fields `row.<field>` may name
     * @param list<string> $parameters query parameters the rule may name
     * @return array{filter: string, params: list<string>, fields: list<string>, compared: array<string, bool>} the filter is PHP over `$p`
     */
    public static function compile(string $rule, array $rowFields, array $parameters): array
    {
        $selector = new self($rowFields, $parameters);
        $filter = $selector->filter(Feel::parse($rule), true);

        return [
            'filter' => $filter,
            'params' => array_values(array_unique($selector->params)),
            'fields' => array_map('strval', array_keys($selector->compared)),
            'compared' => $selector->compared,
        ];
    }

    /**
     * The rows where the node is true, or with `$truth` false the rows where it is false. A row where it is null (an
     * order or a list with null) is in neither.
     *
     * @param array<string, mixed> $node
     */
    private function filter(array $node, bool $truth): string
    {
        switch ($node['t']) {
            case 'and':
            case 'or':
                return sprintf("['%s' => [%s, %s]]", ($node['t'] === 'and') === $truth ? '$and' : '$or', $this->filter($node['l'], $truth), $this->filter($node['r'], $truth));
            case 'not':
                return $this->filter($node['e'], !$truth);
            case 'bin':
                return $this->comparison($node, $truth);
            case 'call':
                if ($node['fn'] !== 'list contains') {
                    throw new FeelException(sprintf('the function "%s" is not allowed in a selector', $node['fn']));
                }
                if (count($node['args']) !== 2) {
                    throw new FeelException(sprintf('list contains takes 2 arguments, got %d', count($node['args'])));
                }
                [$list, $item] = $node['args'];
                if (($field = $this->field($item, true)) !== null && ($param = $this->param($list)) !== null) {
                    return sprintf("[%s => ['%s' => %s]]", $field, $truth ? '$in' : '$nin', $param);
                }
                if (($field = $this->field($list, true)) !== null && ($param = $this->param($item)) !== null) {
                    return $truth ? sprintf('[%s => %s]', $field, $param) : sprintf("[%s => ['\$type' => 'array', '\$ne' => %s]]", $field, $param);
                }
                break;
            case 'quant':
                $holds = $node['predicate'];
                $isVariable = static fn (array $n): bool => $n['t'] === 'id' && $n['name'] === $node['variable'];
                if (!$node['every'] && ($field = $this->field($node['collection'], true)) !== null
                    && $holds['t'] === 'call' && $holds['fn'] === 'list contains' && count($holds['args']) === 2
                    && $isVariable($holds['args'][1]) && ($param = $this->param($holds['args'][0])) !== null) {
                    return sprintf('[%s => [%s => %s]]', $field, $truth ? "'\$in'" : "'\$type' => 'array', '\$nin'", $param);
                }
                break;
        }

        throw new FeelException(sprintf('"%s" is no selector: a field against a parameter or a literal, a list that contains one, and, or, not', $node['op'] ?? $node['fn'] ?? $node['t']));
    }

    /** @param array<string, mixed> $node */
    private function comparison(array $node, bool $truth): string
    {
        $op = (string) $node['op'];
        if (!isset(self::STORE[$op])) {
            throw new FeelException(sprintf('"%s" is not allowed in a selector (no arithmetic)', $op));
        }
        foreach ([[$node['l'], $node['r'], $op], [$node['r'], $node['l'], self::FLIPPED[$op]]] as [$left, $right, $as]) {
            $field = $this->field($left, $as === '=');
            if ($field !== null) {
                $as = $truth ? $as : self::NEGATED[$as];
                // FEEL orders numbers and texts alone, MongoDB orders null and booleans too
                if (in_array($right['t'], ['null', 'bool'], true) && !in_array($as, ['=', '!='], true)) {
                    return 'QueryEngine::given(false)';
                }

                return sprintf("[%s => ['%s' => %s]]", $field, self::STORE[$as], $this->value($right) ?? throw new FeelException('a field is compared with a parameter or a literal'));
            }
        }
        foreach ([[$node['l'], $node['r'], $op], [$node['r'], $node['l'], self::FLIPPED[$op]]] as [$left, $right, $as]) {
            if (self::isLiteral($right) && $this->param($left) !== null) {
                $php = Feel::compile(['t' => 'bin', 'op' => $as, 'l' => $left, 'r' => $right], static fn (string $name): string => '$p[' . var_export($name, true) . ']');

                return sprintf('QueryEngine::given(%s === %s)', $php, $truth ? 'true' : 'false');
            }
        }

        throw new FeelException('a comparison needs a field of the row, or a parameter and a literal');
    }

    /** @param array<string, mixed> $node */
    private function value(array $node): ?string
    {
        return self::isLiteral($node) ? Feel::compile($node, static fn (string $name): string => $name) : $this->param($node);
    }

    /** @param array<string, mixed> $node */
    private static function isLiteral(array $node): bool
    {
        return in_array($node['t'], ['str', 'num', 'bool', 'null'], true) || ($node['t'] === 'neg' && $node['e']['t'] === 'num');
    }

    /** @param array<string, mixed> $node */
    private function param(array $node): ?string
    {
        if ($node['t'] !== 'id') {
            return null;
        }
        if (!in_array($node['name'], $this->parameters, true)) {
            throw new FeelException(sprintf('"%s" is neither row nor a parameter of the query', $node['name']), true);
        }
        $this->params[] = $node['name'];

        return '$p[' . var_export($node['name'], true) . ']';
    }

    /** @param array<string, mixed> $node */
    private function field(array $node, bool $equality): ?string
    {
        if ($node['t'] !== 'path') {
            return null;
        }
        if ($node['target']['t'] !== 'id' || $node['target']['name'] !== 'row') {
            throw new FeelException('a path in a selector is row.<field>, nothing deeper');
        }
        if (!in_array($node['property'], $this->rowFields, true)) {
            throw new FeelException(sprintf('row.%s is not a field of the read model', $node['property']), true);
        }
        $field = Str::camel((string) $node['property']);
        $this->compared[$field] = $equality || ($this->compared[$field] ?? false);

        return var_export($field, true);
    }
}
