<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Feel;

use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Mapping;
use PHPUnit\Framework\TestCase;

/** The reaction payload mapping of extension proposal 0005. */
final class MappingTest extends TestCase
{
    public function testParsesEntriesInAuthorOrder(): void
    {
        $mapping = Mapping::parse('{ requestId: id, product: product }');

        self::assertSame(['requestId', 'product'], array_keys($mapping));
        self::assertSame('id', $mapping['requestId']['name'] ?? null);
    }

    public function testKeepsCommasInsideANestedExpression(): void
    {
        $mapping = Mapping::parse('{ tier: status in ["gold", "silver"], id: id }');

        self::assertSame(['tier', 'id'], array_keys($mapping));
        self::assertSame('in', $mapping['tier']['t'] ?? null);
    }

    /**
     * Catches an `if ... then ... else ...` inside an emitted value that the mapping site reads apart from the
     * condition node: the emitted value is the compiled mapping entry, evaluated on both branches.
     */
    public function testAConditionalEmitValueTakesTheBranchOfTheHandledEvent(): void
    {
        $mapping = Mapping::parse('{ tier: if amount > 100 then "big" else "small", id: id }');
        $php = \Esdm\Generator\Feel\Feel::compile($mapping['tier'], static fn (string $n): string => '$payload[' . var_export($n, true) . ']')['php'];
        $value = static fn (array $payload): mixed => eval('return ' . $php . ';');

        self::assertSame('big', $value(['amount' => 250, 'id' => 'a']));
        self::assertSame('small', $value(['amount' => 100, 'id' => 'a']));
        self::assertSame('small', $value(['amount' => 7, 'id' => 'a']));
    }

    public function testBindsValuesAgainstTheHandledEventFields(): void
    {
        $mapping = Mapping::parse('{ requestId: id, name: customerName }');

        self::assertSame([], Mapping::validate($mapping, ['id', 'customerName']));
        self::assertSame(['name: unknown field "customerName"'], Mapping::validate($mapping, ['id']));
    }

    public function testRejectsAnythingThatIsNotAContextLiteral(): void
    {
        $this->expectException(FeelException::class);
        $this->expectExceptionMessageMatches('/context literal/');

        Mapping::parse('requestId: id');
    }

    public function testRejectsADuplicateKey(): void
    {
        $this->expectException(FeelException::class);
        $this->expectExceptionMessageMatches('/twice/');

        Mapping::parse('{ id: id, id: product }');
    }

    public function testRejectsAnEmptyContext(): void
    {
        $this->expectException(FeelException::class);
        $this->expectExceptionMessageMatches('/at least one field/');

        Mapping::parse('{ }');
    }
}
