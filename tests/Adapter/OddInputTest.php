<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Http\Payload;
use App\Shared\Query\BadQuery;
use App\Shared\Query\QueryEngine;
use App\Shared\Query\QueryString;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/** A body or a query string that does not fit answers 400, never 500. */
final class OddInputTest extends TestCase
{
    /** Catches a body reader that turns broken JSON, an array or null into an empty command. */
    public function testOnlyAJsonObjectIsABody(): void
    {
        foreach (['', '{', '[]', 'null', '"x"', '42', '[{"id": 1}]'] as $body) {
            self::assertNull(Payload::fields($body), var_export($body, true));
        }
        self::assertSame([], Payload::fields('{}'));
        self::assertSame(['id' => 'a', 'tags' => ['x']], Payload::fields('{"id": "a", "tags": ["x"]}'));
    }

    /** Catches a list field that reaches the command as a string or null (a TypeError, so a 500). */
    public function testAFieldOfTheWrongTypeIsNamed(): void
    {
        $types = ['id' => 'string', 'subjects' => 'array', 'lat' => 'number', 'year' => 'integer', 'done' => 'boolean', 'meta' => 'object'];

        self::assertNull(Payload::misfit(['id' => 'a', 'subjects' => [], 'lat' => 1, 'year' => 2026, 'done' => false, 'meta' => ['k' => 1]], $types));
        self::assertNull(Payload::misfit(['id' => null, 'subjects' => null], $types), 'null falls back to the default');
        foreach ([['id' => 42], ['id' => 4.2], ['subjects' => 'x'], ['subjects' => ['k' => 'v']], ['id' => ['a']], ['lat' => '1'], ['year' => 1.5], ['done' => 'ja'], ['meta' => 'x']] as $data) {
            self::assertSame(array_key_first($data), Payload::misfit($data, $types), json_encode($data));
        }
        self::assertSame(
            ['error' => 'INVALID_INPUT', 'message' => 'subjects must be an array', 'details' => ['errorCode' => 'INVALID_INPUT', 'command' => 'add-copy', 'field' => 'subjects']],
            Payload::refusal('add-copy', 'subjects', 'array'),
        );
    }

    /** Catches a controller that builds the command before it checked the body. */
    public function testEveryCommandChecksItsBodyFirst(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $controller = Fixtures::files('library', $target)['src/Circulation/Api/CirculationController.php'];
            $actions = substr_count($controller, "methods: ['POST'])]");
            self::assertSame($actions, substr_count($controller, "\$data = \$this->payload(\$request);\n        if (\$data === null) {\n            [\$status, \$body] = Errors::invalidInput("), $target);
            self::assertSame($actions, substr_count($controller, 'Payload::check($data, $types)'), $target);
            self::assertStringContainsString("'subjects' => ['array', 'string']", $controller, $target);
        }
        // one emitter above the store seam: both targets read a body the same way
        self::assertSame(Fixtures::files('library', 'esdb')['src/Circulation/Api/CirculationController.php'], Fixtures::files('library', 'pg')['src/Circulation/Api/CirculationController.php']);
    }

    /** Catches a page number past the integer range that wraps into a float and breaks the slice (a 500). */
    public function testAPageNumberBeyondTheIntegerRangeIsRefused(): void
    {
        $q = Fixtures::load(Fixtures::files('library', 'pg')['src/Circulation/Query/ListLoansQuery.php'], 'OddInputTest\\Library', 'ListLoansQuery');
        $rows = [['id' => 'l1', 'copy_id' => 'c1', 'reader_id' => 'r1', 'title' => 'T', 'due_at' => '2026-12-01', 'held_for' => '', 'returned_on' => '', 'status' => 'open']];

        foreach (['page=99999999999999999999', 'pageSize=99999999999999999999', 'page=-99999999999999999999'] as $qs) {
            try {
                QueryEngine::run($q::SPEC, $q::constraints(), $rows, QueryString::parse($qs));
                self::fail($qs . ' was answered');
            } catch (BadQuery $e) {
                self::assertSame('INVALID_PARAMETER', $e->body()['details']['errorCode'], $qs);
            }
        }
        // the largest page that converts lies past the last one: no rows, the same total
        $answer = QueryEngine::run($q::SPEC, $q::constraints(), $rows, QueryString::parse('page=' . PHP_INT_MAX));
        self::assertSame(['items' => [], 'total' => 1], $answer);
    }
}
