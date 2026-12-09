<?php

declare(strict_types=1);

namespace Esdm\Generator\Feel;

/**
 * Recursive-descent parser for the FEEL subset (proposal 0002). Produces an
 * array AST. Precedence: or < and < comparison < primary.
 *
 * Supported: comparisons (= != < <= > >=), and/or/not(...), membership
 * (x in [a, b]), parentheses, string/number/boolean literals, identifiers
 * (field references) and the niladic functions today()/now().
 */
final class Parser
{
    private const FUNCTIONS = ['date', 'duration', 'contains', 'count', 'sum'];
    private const COMPARISONS = ['=', '!=', '<', '<=', '>', '>='];

    private int $i = 0;

    /** A context literal is a value only in the rules that take one. */
    private bool $contexts = false;

    /** @var list<array{type: string, value: string}> */
    private array $tokens = [];

    /** @return array<string, mixed> */
    public static function parse(string $source, bool $contexts = false): array
    {
        $parser = new self();
        $parser->contexts = $contexts;
        $parser->tokens = Lexer::tokenize($source);
        $ast = $parser->parseOr();
        $parser->expectType('eof');

        return $ast;
    }

    /** @return array{type: string, value: string} */
    private function peek(): array
    {
        return $this->tokens[$this->i];
    }

    private function advance(): void
    {
        $this->i++;
    }

    private function at(string $value): bool
    {
        return $this->peek()['value'] === $value;
    }

    private function isKeyword(string $keyword): bool
    {
        $token = $this->peek();

        return $token['type'] === 'name' && $token['value'] === $keyword;
    }

    private function eat(string $value): void
    {
        if (!$this->at($value)) {
            throw new FeelException(sprintf('Expected "%s", got "%s"', $value, $this->peek()['value']));
        }
        $this->advance();
    }

    private function expectType(string $type): void
    {
        if ($this->peek()['type'] !== $type) {
            throw new FeelException(sprintf('Expected %s, got "%s"', $type, $this->peek()['value']));
        }
    }

    /** @return array<string, mixed> */
    private function parseOr(): array
    {
        // `every x in xs satisfies p` and its `some` twin bind the variable for the predicate only.
        if ($this->isKeyword('every') || $this->isKeyword('some')) {
            $every = $this->isKeyword('every');
            $this->advance();
            $variable = $this->peek()['value'];
            $this->expectType('name');
            $this->advance();
            if (!$this->isKeyword('in')) {
                throw new FeelException('Expected "in" in a quantified expression');
            }
            $this->advance();
            $collection = $this->parsePostfix();
            if (!$this->isKeyword('satisfies')) {
                throw new FeelException('Expected "satisfies" in a quantified expression');
            }
            $this->advance();

            return ['t' => 'quant', 'every' => $every, 'variable' => $variable,
                'collection' => $collection, 'predicate' => $this->parseOr()];
        }

        // `if` sits at the lowest precedence, so its branches are whole expressions and it needs
        // no parentheses to hold them.
        if ($this->isKeyword('if')) {
            $this->advance();
            $condition = $this->parseOr();
            if (!$this->isKeyword('then')) {
                throw new FeelException('Expected "then" in a conditional');
            }
            $this->advance();
            $whenTrue = $this->parseOr();
            if (!$this->isKeyword('else')) {
                throw new FeelException('Expected "else" in a conditional');
            }
            $this->advance();

            return ['t' => 'cond', 'c' => $condition, 'a' => $whenTrue, 'b' => $this->parseOr()];
        }

        $left = $this->parseAnd();
        while ($this->isKeyword('or')) {
            $this->advance();
            $left = ['t' => 'or', 'l' => $left, 'r' => $this->parseAnd()];
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseAnd(): array
    {
        $left = $this->parseComparison();
        while ($this->isKeyword('and')) {
            $this->advance();
            $left = ['t' => 'and', 'l' => $left, 'r' => $this->parseComparison()];
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseComparison(): array
    {
        $left = $this->parseAdditive();
        $token = $this->peek();

        if ($token['type'] === 'op' && in_array($token['value'], self::COMPARISONS, true)) {
            $this->advance();

            return ['t' => 'bin', 'op' => $token['value'], 'l' => $left, 'r' => $this->parseAdditive()];
        }

        if ($this->isKeyword('in')) {
            $this->advance();

            return $this->parseMembership($left);
        }

        // `x between a and b` is sugar for two comparisons; desugaring here keeps every
        // compiler in the family unaware that it exists.
        if ($this->isKeyword('between')) {
            $this->advance();
            $low = $this->parseAdditive();
            if (!$this->isKeyword('and')) {
                throw new FeelException('Expected "and" in a between expression');
            }
            $this->advance();

            return self::range($left, $low, $this->parseAdditive());
        }

        return $left;
    }

    /**
     * Left-associative, and binding tighter than any comparison.
     *
     * @return array<string, mixed>
     */
    private function parseAdditive(): array
    {
        $left = $this->parseMultiplicative();
        while ($this->at('+') || $this->at('-')) {
            $op = $this->peek()['value'];
            $this->advance();
            $left = ['t' => 'bin', 'op' => $op, 'l' => $left, 'r' => $this->parseMultiplicative()];
        }

        return $left;
    }

    /**
     * Binds tighter than `+` and `-`.
     *
     * @return array<string, mixed>
     */
    private function parseMultiplicative(): array
    {
        $left = $this->parsePostfix();
        while ($this->at('*') || $this->at('/')) {
            $op = $this->peek()['value'];
            $this->advance();
            $left = ['t' => 'bin', 'op' => $op, 'l' => $left, 'r' => $this->parsePostfix()];
        }

        return $left;
    }

    /**
     * `a.b` binds tighter than any operator.
     *
     * @return array<string, mixed>
     */
    private function parsePostfix(): array
    {
        $node = $this->parsePrimary();
        while ($this->at('.') || $this->at('[')) {
            if ($this->at('[')) {
                // `events[type = "removed"]`: inside the brackets a bare name is a property of the item
                $this->advance();
                $condition = $this->parseOr();
                $this->eat(']');
                $node = ['t' => 'filter', 'target' => $node, 'cond' => $condition];
                continue;
            }
            $this->advance();
            $property = $this->peek()['value'];
            $this->expectType('name');
            $this->advance();
            $node = ['t' => 'path', 'target' => $node, 'property' => $property];
        }

        return $node;
    }

    /**
     * `{ set: { paid: event.paid }, "move-to-free-plan": { id: state.id } }`: keys are names or
     * string literals, in author order.
     *
     * @return array<string, mixed>
     */
    private function parseContext(): array
    {
        $this->eat('{');
        $entries = [];
        while (!$this->at('}')) {
            $token = $this->peek();
            if ($token['type'] === 'str') {
                $key = substr($token['value'], 1, -1);
            } elseif ($token['type'] === 'name') {
                $key = $token['value'];
            } else {
                throw new FeelException(sprintf('Expected a context key, got "%s"', $token['value']));
            }
            $this->advance();
            $this->eat(':');
            if (array_key_exists($key, $entries)) {
                throw new FeelException(sprintf('Context assigns "%s" twice', $key));
            }
            $entries[$key] = $this->parseOr();
            if (!$this->at(',')) {
                break;
            }
            $this->advance();
        }
        $this->eat('}');

        return ['t' => 'ctx', 'entries' => $entries];
    }

    /** Returns the function name if this token (plus maybe the next) starts a supported call. */
    private function functionName(string $name): ?string
    {
        if (
            ($name === 'starts' || $name === 'ends')
            && ($this->tokens[$this->i + 1]['value'] ?? '') === 'with'
            && ($this->tokens[$this->i + 2]['value'] ?? '') === '('
        ) {
            return $name . ' with';
        }
        if (
            $name === 'list'
            && ($this->tokens[$this->i + 1]['value'] ?? '') === 'contains'
            && ($this->tokens[$this->i + 2]['value'] ?? '') === '('
        ) {
            return 'list contains';
        }
        if (in_array($name, self::FUNCTIONS, true) && ($this->tokens[$this->i + 1]['value'] ?? '') === '(') {
            return $name;
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function arguments(): array
    {
        $this->eat('(');
        $args = [];
        if (!$this->at(')')) {
            $args[] = $this->parseOr();
            while ($this->at(',')) {
                $this->advance();
                $args[] = $this->parseOr();
            }
        }
        $this->eat(')');

        return $args;
    }

    /**
     * `x in [a, b]` stays a membership test; `x in [1..10]` desugars to a range.
     *
     * @param array<string, mixed> $left
     * @return array<string, mixed>
     */
    private function parseMembership(array $left): array
    {
        $this->eat('[');
        if ($this->at(']')) {
            $this->eat(']');

            return ['t' => 'in', 'e' => $left, 'list' => []];
        }

        $first = $this->parsePrimary();
        if ($this->at('..')) {
            $this->advance();
            $high = $this->parsePrimary();
            $this->eat(']');

            return self::range($left, $first, $high);
        }

        $items = [$first];
        while ($this->at(',')) {
            $this->advance();
            $items[] = $this->parsePrimary();
        }
        $this->eat(']');

        return ['t' => 'in', 'e' => $left, 'list' => $items];
    }

    /**
     * @param array<string, mixed> $value
     * @param array<string, mixed> $low
     * @param array<string, mixed> $high
     * @return array<string, mixed>
     */
    private static function range(array $value, array $low, array $high): array
    {
        return [
            't' => 'and',
            'l' => ['t' => 'bin', 'op' => '>=', 'l' => $value, 'r' => $low],
            'r' => ['t' => 'bin', 'op' => '<=', 'l' => $value, 'r' => $high],
        ];
    }

    /** @return array<string, mixed> */
    private function parsePrimary(): array
    {
        $token = $this->peek();

        if ($this->at('-')) {
            $this->advance();
            if ($this->peek()['type'] === 'num') {
                $value = $this->peek()['value'];
                $this->advance();

                return ['t' => 'num', 'v' => -(str_contains($value, '.') ? (float) $value : (int) $value)];
            }

            return ['t' => 'neg', 'e' => $this->parsePrimary()];
        }

        if ($this->contexts && $this->at('{')) {
            return $this->parseContext();
        }

        if ($this->at('(')) {
            $this->advance();
            $expr = $this->parseOr();
            $this->eat(')');

            return $expr;
        }

        if ($this->isKeyword('not')) {
            $this->advance();
            $this->eat('(');
            $expr = $this->parseOr();
            $this->eat(')');

            return ['t' => 'not', 'e' => $expr];
        }

        if ($token['type'] === 'num') {
            $this->advance();

            return ['t' => 'num', 'v' => str_contains($token['value'], '.') ? (float) $token['value'] : (int) $token['value']];
        }

        if ($token['type'] === 'str') {
            $this->advance();

            return ['t' => 'str', 'v' => substr($token['value'], 1, -1)];
        }

        if ($token['type'] === 'name') {
            $name = $token['value'];

            if ($name === 'true' || $name === 'false') {
                $this->advance();

                return ['t' => 'bool', 'v' => $name === 'true'];
            }

            // Without this, `null` lexes as a name and binds as an unknown field.
            if ($name === 'null') {
                $this->advance();

                return ['t' => 'null'];
            }

            // FEEL spells some function names with a space, so the name is up to two tokens.
            $function = $this->functionName($name);
            if ($function !== null) {
                $this->advance();
                if (str_contains($function, ' ')) {
                    $this->advance();
                }

                return ['t' => 'call', 'fn' => $function, 'args' => $this->arguments()];
            }

            if ($name === 'today' || $name === 'now') {
                $this->advance();
                $this->eat('(');
                $this->eat(')');

                return ['t' => 'call', 'fn' => $name, 'args' => []];
            }

            $this->advance();

            return ['t' => 'id', 'name' => $name];
        }

        throw new FeelException(sprintf('Unexpected token "%s"', $token['value']));
    }
}
