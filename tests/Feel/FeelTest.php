<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Feel;

use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeelTest extends TestCase
{
    public function testParsesComparisonsWithClockFunctions(): void
    {
        self::assertSame([
            't' => 'bin',
            'op' => '>=',
            'l' => ['t' => 'id', 'name' => 'validUntil'],
            'r' => ['t' => 'call', 'fn' => 'today', 'args' => []],
        ], Feel::parse('validUntil >= today()'));
    }

    public function testPrecedenceOrIsLooserThanAnd(): void
    {
        self::assertSame('or', Feel::parse('a = 1 and b = 2 or c = 3')['t']);
    }

    public function testParsesMembershipOverLiteralLists(): void
    {
        self::assertSame([
            't' => 'in',
            'e' => ['t' => 'id', 'name' => 'status'],
            'list' => [['t' => 'str', 'v' => 'sent'], ['t' => 'str', 'v' => 'drafted']],
        ], Feel::parse('status in ["sent", "drafted"]'));
    }

    public function testParsesNotAndParentheses(): void
    {
        self::assertSame([
            't' => 'not',
            'e' => ['t' => 'bin', 'op' => '=', 'l' => ['t' => 'id', 'name' => 'paid'], 'r' => ['t' => 'bool', 'v' => true]],
        ], Feel::parse('not (paid = true)'));
    }

    #[DataProvider('malformedExpressions')]
    public function testRejectsMalformedExpressions(string $source): void
    {
        $this->expectException(FeelException::class);
        Feel::parse($source);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedExpressions(): iterable
    {
        yield 'unclosed paren' => ['('];
        yield 'dangling operator' => ['a >'];
        yield 'unknown operator' => ['a ~ b'];
        yield 'unclosed list' => ['a in [1, 2'];
    }

    public function testANegativeLiteralFoldsSoTheEmittedCodeReadsNaturally(): void
    {
        self::assertSame(['t' => 'num', 'v' => -1], Feel::parse('amount > -1')['r']);
    }

    public function testBetweenAndRangesDesugarIntoTwoComparisons(): void
    {
        $expected = Feel::parse('qty >= 1 and qty <= 10');

        self::assertSame($expected, Feel::parse('qty between 1 and 10'));
        self::assertSame($expected, Feel::parse('qty in [1..10]'));
    }

    public function testMembershipStaysMembership(): void
    {
        self::assertSame('in', Feel::parse('status in ["a", "b"]')['t']);
    }

    public function testAConditionalWithoutAnElseIsRejected(): void
    {
        $this->expectException(FeelException::class);

        Feel::parse('if a then b');
    }

    /** @return iterable<string, array{string, mixed, mixed, bool}> */
    public static function typedEqualities(): iterable
    {
        yield '1 = true' => ['x = true', 1, null, false];
        yield '"yes" = true' => ['x = true', 'yes', null, false];
        yield 'true = true' => ['x = true', true, null, true];
        yield '1 != true' => ['x != true', 1, null, true];
        yield '0 = false' => ['x = false', 0, null, false];
        yield 'empty text = false' => ['x = false', '', null, false];
        yield 'false = false' => ['x = false', false, null, true];
        yield '0 = null' => ['x = null', 0, null, false];
        yield 'null = null' => ['x = null', null, null, true];
        yield 'true = 1' => ['x = 1', true, null, false];
        yield 'text 1 = 1' => ['x = 1', '1', null, false];
        yield '1.0 = 1' => ['x = 1', 1.0, null, true];
        yield '1 = 1' => ['x = 1', 1, null, true];
        yield 'text 1 != 1' => ['x != 1', '1', null, true];
        yield '1 = text 1' => ['x = "1"', 1, null, false];
        yield 'text = text' => ['x = "1"', '1', null, true];
        yield 'null = empty text' => ['x = ""', null, null, false];
        yield 'field 1 = field true' => ['x = y', 1, true, false];
        yield 'field 2 = field 2.0' => ['x = y', 2, 2.0, true];
        yield 'field text 2 != field 2' => ['x != y', '2', 2, true];
    }
}
