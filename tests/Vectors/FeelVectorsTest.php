<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use App\Shared\Feel\Feel as Runtime;
use Esdm\Generator\Adapter\Common\BoundarySpec;
use Esdm\Generator\Adapter\Common\ProcessSpec;
use Esdm\Generator\Feel\Checker;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Mapping;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** FEEL of the shared vectors, through every place of an app that compiles an expression. */
final class FeelVectorsTest extends TestCase
{
    private const CLASSES = [
        '/takes a literal of the form/' => 'FEEL_DURATION',
        '/is no existing day/' => 'FEEL_DATE',
        '/arguments?, got/' => 'FEEL_ARITY',
        '/unknown field/' => 'FEEL_UNKNOWN_FIELD',
        '/arithmetic on/' => 'FEEL_ARITHMETIC_TYPE',
        '/literal zero/' => 'FEEL_ZERO_DIVISOR',
        '/has no order|do not compare|compared with a date|none of the declared|not a boolean|needs a/' => 'FEEL_TYPE',
    ];

    // blueprint-test: V.feel
    public function testEveryExpressionGivesItsValueAtEverySiteOrItsErrorClass(): void
    {
        Vectors::check(Vectors::load('feel'), static function (array $input): array {
            $answer = self::answer($input['expression'], $input['fields']);

            return is_array($answer) ? $answer : ['value' => $answer($input['context'])];
        });
    }

    // blueprint-test: V.feel-product-sample
    public function testTheSampledPlacesOfEveryProduct(): void
    {
        $places = [];
        foreach (Vectors::load('feel-product')['data']['sample'] as $sample) {
            $places[$sample['case']][] = $sample['place'];
        }
        self::product(static fn (string $case): array => $places[$case] ?? []);
    }

    // blueprint-test: V.feel-product
    #[Group('full')]
    public function testEveryCombinationOfTheValues(): void
    {
        self::product(static fn (): ?array => null);
    }

    // blueprint-test: V.mapping
    public function testAMappingAssignsItsFieldsInTheOrderOfTheAuthor(): void
    {
        $suite = Vectors::load('mapping');
        Vectors::check($suite, static function (array $input) use ($suite): array {
            try {
                $mapping = Mapping::parse($input['mapping']);
            } catch (FeelException) {
                return ['error' => 'MAPPING_SYNTAX'];
            }
            $errors = Mapping::check($mapping, self::scope($suite['data']['fields']));
            if ($errors !== []) {
                return ['error' => self::errorClass($errors[0])];
            }
            $event = self::event($input['event']);
            $value = [];
            foreach ($mapping as $key => $ast) {
                $value[] = [$key, self::code(Mapping::value($ast))(null, $event, [], [])];
            }

            return ['value' => $value];
        });
    }

    /** @param \Closure(string): (list<int>|null) $places null stands for every place */
    private static function product(\Closure $places): void
    {
        $suite = Vectors::load('feel-product');
        $failures = [];
        $asked = 0;
        foreach ($suite['cases'] as $case) {
            $wanted = $places($case['id']);
            if ($wanted === []) {
                continue;
            }
            $contexts = [[]];
            foreach ($case['input']['over'] as $name => $list) {
                $next = [];
                foreach ($contexts as $context) {
                    foreach ($suite['data']['values'][$list] as $value) {
                        $next[] = $context + [$name => $value];
                    }
                }
                $contexts = $next;
            }
            self::assertSameSize($contexts, $case['expect']['value'], $case['id']);
            $answer = self::answer($case['input']['expression'], $case['input']['fields']);
            foreach ($wanted ?? array_keys($contexts) as $place) {
                $asked++;
                $got = is_array($answer) ? $answer : $answer($contexts[$place]);
                array_push($failures, ...Vectors::differs($case['id'] . ' at ' . $place, $got, $case['expect']['value'][$place]));
            }
        }
        Vectors::report('feel-product', $failures, $asked);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{error: string}|\Closure(array<string, mixed>): mixed
     */
    private static function answer(string $expression, array $fields): array|\Closure
    {
        try {
            $ast = Feel::parse($expression);
        } catch (FeelException) {
            return ['error' => 'FEEL_SYNTAX'];
        }
        $errors = Checker::check($ast, self::scope($fields));

        return $errors !== [] ? ['error' => self::errorClass($errors[0])] : self::evaluator($ast);
    }

    /**
     * One expression through every place that compiles FEEL: the sites must agree, a predicate gives no null.
     *
     * @param array<string, mixed> $ast
     * @return \Closure(array<string, mixed>): mixed
     */
    private static function evaluator(array $ast): \Closure
    {
        $process = self::underState($ast);
        $guard = static fn (string $name): string => '$state->' . Str::camel($name);
        $mapping = self::code(Mapping::value($ast));
        $value = self::code(Feel::compile($process, ProcessSpec::root(...)));
        $predicates = [
            self::code(Feel::predicate($process, ProcessSpec::root(...))),
            self::code(BoundarySpec::rule($ast)),
        ];
        $guarded = self::code(Feel::predicate($ast, $guard));
        $isPredicate = in_array($ast['t'], ['or', 'and', 'not', 'in', 'quant'], true)
            || $ast['t'] === 'bin' && in_array($ast['op'], ['=', '!=', '<', '<=', '>', '>='], true);

        return static function (array $context) use ($mapping, $value, $predicates, $guarded, $isPredicate): mixed {
            $state = new class() extends \stdClass {
                public function __get(string $name): mixed
                {
                    return null;
                }
            };
            foreach ($context as $name => $v) {
                $state->{Str::camel($name)} = $v;
            }
            $got = $mapping(null, self::event($context), [], []);
            self::assertSame($got, $value($context, null, [], []), 'a process manager and a mapping disagree');
            foreach ($predicates as $predicate) {
                self::assertSame($got === true, $predicate($context, null, [], $context), 'a predicate site disagrees');
            }
            self::assertSame($got === true, $guarded($state, null, [], []), 'a guard disagrees');

            return $isPredicate && $got === null ? false : $got;
        };
    }

    /** @return \Closure(mixed, mixed, array<mixed>, array<string, mixed>): mixed the compiled text as a function of the names its sites have */
    private static function code(string $php): \Closure
    {
        return eval('use ' . Runtime::class . '; return static fn (mixed $state, mixed $event, array $events, array $keys): mixed => ' . $php . ';');
    }

    /** @param array<string, mixed> $context */
    private static function event(array $context): object
    {
        $payload = [];
        foreach ($context as $name => $value) {
            $payload[Str::camel($name)] = $value;
        }

        return (object) ['payload' => $payload];
    }

    /**
     * The same expression with its names read from `state`, as a process manager writes them.
     *
     * @param array<mixed> $node
     * @param list<string> $bound
     * @return array<mixed>
     */
    private static function underState(array $node, array $bound = []): array
    {
        if (($node['t'] ?? null) === 'id') {
            return in_array($node['name'], $bound, true) ? $node : ['t' => 'path', 'target' => ['t' => 'id', 'name' => 'state'], 'property' => $node['name']];
        }
        $own = match ($node['t'] ?? null) {
            'quant' => [$node['variable']],
            'filter' => ['item', ...$node['names']],
            default => [],
        };
        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $node[$key] = self::underState($child, in_array($key, ['predicate', 'cond'], true) ? [...$bound, ...$own] : $bound);
            }
        }

        return $node;
    }

    /**
     * Names whose types are words or JSON Schemas.
     *
     * @param array<string, mixed> $fields
     * @return array<string, array<string, mixed>>
     */
    private static function scope(array $fields): array
    {
        return array_map(static fn (mixed $type): array => $type === 'any' ? Type::ANY : Type::ofSchema(is_string($type) ? ['type' => $type] : $type), $fields);
    }

    private static function errorClass(string $text): string
    {
        foreach (self::CLASSES as $pattern => $class) {
            if (preg_match($pattern, $text) === 1) {
                return $class;
            }
        }

        return 'no class for "' . $text . '"';
    }
}
