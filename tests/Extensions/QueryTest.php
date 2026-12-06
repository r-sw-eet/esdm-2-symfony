<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use App\Shared\Query\BadQuery;
use App\Shared\Query\QueryEngine;
use App\Shared\Query\QueryString;
use App\Shared\Query\Text;
use Esdm\Generator\Adapter\Common\QuerySpec;
use Esdm\Generator\Adapter\Common\QuerySpecException;
use Esdm\Generator\Adapter\SymfonyPostgres\SymfonyPostgresAdapter;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Selector;
use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\ModelFactory;
use Esdm\Generator\Model\Query;
use PHPUnit\Framework\TestCase;

/** Proposals 0008 and 0009: the selector compiler, the emitted query classes and the runtime. */
final class QueryTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        $row = static fn (string $id, string $name, string $district, array $codes): array => [
            'id' => $id, 'slug' => strtolower($id), 'name' => $name, 'district' => $district, 'branch_codes' => $codes, 'listed_on' => '2026-01-0' . strlen($id),
        ];

        return [
            $row('a', 'Zimmer', 'ML', ['28.41']),
            $row('b', 'Öhler', 'HTQ', ['25.62']),
            $row('c', 'Ohm', 'ML', ['25.62', '28.41']),
            $row('d', '12-Achs', 'OQ', ['25.62']),
            $row('e', '5-Achs', 'OQ', ['24.51']),
        ];
    }

    private static function query(string $example, string $file, string $class): string
    {
        $source = Fixtures::files($example, 'pg')['src/Listing/Query/' . $file . '.php'];

        return Fixtures::load($source, 'QueryTest\\' . ucfirst($example), $class);
    }

    /** @return array<string, mixed> */
    private static function answer(string $class, string $qs): array
    {
        return QueryEngine::run($class::SPEC, $class::constraints(), self::rows(), QueryString::parse($qs));
    }

    /** Catches byte order: Ö must sort as Oe (before Ohm) and 5 before 12. */
    public function testNamesSortLikeAPhoneBook(): void
    {
        $q = self::query('directory', 'FindCompaniesQuery', 'FindCompaniesQuery');
        $names = array_column(self::answer($q, 'sort=name')['items'], 'name');

        self::assertSame(['5-Achs', '12-Achs', 'Öhler', 'Ohm', 'Zimmer'], $names);
        self::assertSame('oehler', Text::sortCopy('Öhler'));
    }

    /** Catches a list request that computes every row's sort copy again: a worker keeps them, bounded. */
    public function testAWorkerKeepsSortCopiesAndBoundsThem(): void
    {
        $kept = new \ReflectionProperty(Text::class, 'sortCopies');
        $kept->setValue(null, []);
        self::assertSame('maschinenbau 0212', Text::sortCopy('Maschinenbau 12'));
        self::assertSame(['Maschinenbau 12' => 'maschinenbau 0212'], $kept->getValue());
        self::assertSame('maschinenbau 0212', Text::sortCopy('Maschinenbau 12'));

        // FOLDED_LIMIT 50 000 entries (blueprint memos): a full memo is cleared as a whole
        $kept->setValue(null, array_fill_keys(array_map('strval', range(1, 50_000)), 'x'));
        self::assertSame('oehler', Text::sortCopy('Öhler'));
        self::assertSame(['Öhler' => 'oehler'], $kept->getValue());
    }

    /** Catches a constraint applied while its parameter is absent, and `some` read as `every`. */
    public function testAConstraintAppliesOnlyWhenItsParametersAreGiven(): void
    {
        $q = self::query('directory', 'FindCompaniesQuery', 'FindCompaniesQuery');

        self::assertSame(5, self::answer($q, '')['total']);
        self::assertSame(['e', 'c', 'a'], array_column(self::answer($q, 'branches=28.41&branches=24.51&districts=ML&districts=OQ')['items'], 'id'));
        self::assertSame(['c', 'a'], array_column(self::answer($q, 'branch=28.41')['items'], 'id'));
    }

    /** Catches paging that counts the page's rows instead of all matches. */
    public function testTotalCountsEveryMatchAndThePageCutsTheItems(): void
    {
        $q = self::query('directory', 'FindCompaniesQuery', 'FindCompaniesQuery');
        $answer = self::answer($q, 'sort=name&pageSize=2&page=2');

        self::assertSame(5, $answer['total']);
        self::assertSame(['Öhler', 'Ohm'], array_column($answer['items'], 'name'));
    }

    /** Catches a misfit request that is silently ignored instead of answered with 400. */
    public function testAMisfitRequestIsRefusedWithTheParameterNamed(): void
    {
        $q = self::query('directory', 'FindCompaniesQuery', 'FindCompaniesQuery');
        foreach (['pageSize=51' => ['pageSize must be at most 50', 'INVALID_PARAMETER'], 'page=two' => ['page must be an integer', 'INVALID_PARAMETER'], 'district=ML' => ['district is not a parameter of find-companies', 'UNKNOWN_PARAMETER']] as $qs => [$message, $code]) {
            try {
                self::answer($q, $qs);
                self::fail($qs . ' was accepted');
            } catch (BadQuery $e) {
                self::assertSame(['error' => 'INVALID_INPUT', 'message' => $message, 'details' => ['errorCode' => $code, 'query' => 'find-companies', 'parameter' => explode('=', $qs)[0]]], $e->body());
            }
        }
    }

    /** Catches a one-row query that answers 404 or the bare row instead of an empty list. */
    public function testAOneRowQueryAnswersAList(): void
    {
        $q = self::query('directory', 'GetCompanyBySlugQuery', 'GetCompanyBySlugQuery');

        self::assertSame(1, self::answer($q, 'slug=b')['total']);
        self::assertSame(['items' => [], 'total' => 0], self::answer($q, 'slug=nobody'));
    }

    /** Catches a selector compiler that lets arithmetic or an unknown name through. */
    public function testTheSelectorRefusesWhatIsNotASelector(): void
    {
        $column = static fn (string $f): string => $f;
        foreach (['row.a + 1 > 2', 'row.zzz = a', 'nobody = row.a', 'every x in row.a satisfies x = a'] as $rule) {
            try {
                Selector::compile($rule, ['a'], ['a'], $column);
                self::fail($rule . ' was accepted');
            } catch (FeelException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('!QueryEngine::eq(($row[\'a\'] ?? null), ($p[\'a\'] ?? null))', Selector::compile('row.a != a', ['a'], ['a'], $column)['php']);
    }

    /** Catches a search that finds exact words only: prefix, typo and the umlaut's second spelling. */
    public function testSearchMatchesByWordWithPrefixTypoAndSecondSpelling(): void
    {
        self::assertSame([['fraesen', 'frasen']], Text::storedWords('Fräsen', true), 'ä folds to ae; a is the second spelling');
        self::assertSame([['fraesen', null]], Text::storedWords('Fräsen', false));
        self::assertSame(1, Text::osaDistance('werkzueg', 'werkzeug'), 'a swap is one typo (OSA)');
        self::assertSame('werkzeug', Text::stem('werkzeugen'));
        self::assertSame('kasse', Text::stem('kasse'), 'a word under five letters after the cut keeps its e');
    }

    /** Catches a stemmer that falls back to a shorter suffix when the longest leaves under five letters (0009 section 1). */
    public function testTheStemmerCutsTheLongestSuffixOnlyAndKeepsUeAeOeWhole(): void
    {
        $cases = ['werkzeugen' => 'werkzeug', 'drehen' => 'drehen', 'fraesen' => 'fraes', 'blaues' => 'blaue', 'kasse' => 'kasse', 'lieferanten' => 'lieferant', 'bauern' => 'bauer'];
        self::assertSame($cases, array_map(Text::stem(...), array_combine(array_keys($cases), array_keys($cases))));
    }

    /** Catches a generator that compiles a query whose parameter no constraint uses. */
    public function testAnUnusedParameterIsAGeneratorError(): void
    {
        $documents = (new DocumentLoader())->loadDirectory(dirname(__DIR__, 2) . '/examples/directory/model');
        foreach ($documents as &$document) {
            if (($document['kind'] ?? '') === 'query' && $document['name'] === 'find-companies') {
                array_shift($document['constraints']);
            }
        }
        unset($document);
        $model = (new ModelFactory())->create($documents);

        $this->expectException(QuerySpecException::class);
        $this->expectExceptionMessage('districts');
        (new SymfonyPostgresAdapter())->generate($model, ['namespace' => 'App', 'appName' => 'directory']);
    }

    /** @return list<array<string, mixed>> */
    private static function tasks(int $count): array
    {
        return array_map(static fn (int $n): array => ['id' => sprintf('t%03d', $n), 'title' => 'Task ' . $n], range(1, $count));
    }

    /** Catches a one-row query without the annotation that still answers the bare row or 404. */
    public function testAnUnannotatedLookupAnswersTheEnvelope(): void
    {
        $source = Fixtures::files('todo', 'pg')['src/Tasks/Query/GetTaskQuery.php'];
        $q = Fixtures::load($source, 'QueryTest\\TodoGet', 'GetTaskQuery');
        $hit = QueryEngine::run($q::SPEC, $q::constraints(), self::tasks(3), QueryString::parse('id=t002'));
        $miss = QueryEngine::run($q::SPEC, $q::constraints(), self::tasks(3), QueryString::parse('id=nope'));

        self::assertSame(['items' => [['id' => 't002', 'title' => 'Task 2']], 'total' => 1], $hit);
        self::assertSame(['items' => [], 'total' => 0], $miss);
    }

    /** Catches an unannotated list that answers a bare array or skips the default page of 50. */
    public function testAnUnannotatedListPagesAtFifty(): void
    {
        $source = Fixtures::files('todo', 'pg')['src/Tasks/Query/ListTasksQuery.php'];
        $q = Fixtures::load($source, 'QueryTest\\TodoList', 'ListTasksQuery');
        $answer = QueryEngine::run($q::SPEC, $q::constraints(), self::tasks(60), QueryString::parse(''));
        $second = QueryEngine::run($q::SPEC, $q::constraints(), self::tasks(60), QueryString::parse('page=2'));

        self::assertCount(50, $answer['items']);
        self::assertSame(60, $answer['total']);
        self::assertCount(10, $second['items']);
    }

    /** Catches a controller that keeps the old finder route for a query without the annotation. */
    public function testEveryQueryRoutesThroughTheEngine(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $controller = Fixtures::files('todo', $target)['src/Tasks/Api/TasksController.php'];
            self::assertStringContainsString('GetTaskQuery::SPEC', $controller, $target);
            self::assertStringContainsString('ListDeletedTasksQuery::SPEC', $controller, $target);
            self::assertStringNotContainsString('NOT_FOUND', $controller, $target);
        }
    }

    /** Catches a generator that compiles the prose constraints of a query without the annotation (0008 W1). */
    public function testProseConstraintsOfAnUnannotatedQueryAreNotApplied(): void
    {
        $model = Fixtures::model('directory');
        foreach ($model->boundedContexts as $context) {
            foreach ($context->queries as $query) {
                if ($query->constraints === []) {
                    continue;
                }
                $plain = new Query($query->name, $query->domain, $query->boundedContext, $query->readModel, $query->parameters, $query->constraints, [], $query->listResult, $query->rawParameters);
                $readModel = $context->readModel($query->readModel);
                self::assertNotNull($readModel);
                self::assertNotSame([], QuerySpec::build($query, $readModel)['constraints']);
                self::assertSame([], QuerySpec::build($plain, $readModel)['constraints']);

                return;
            }
        }
        self::fail('the directory example has no query with constraints');
    }
}
