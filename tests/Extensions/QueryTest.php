<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use App\Shared\Query\Text;
use Esdm\Generator\Tests\Live\App;
use PHPUnit\Framework\TestCase;

/** Proposals 0008 and 0009: the texts of the runtime and the routes of the queries. */
final class QueryTest extends TestCase
{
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

    /** Catches a stemmer that falls back to a shorter suffix when the longest leaves under five letters (0009 section 1). */
    public function testTheStemmerCutsTheLongestSuffixOnlyAndKeepsUeAeOeWhole(): void
    {
        $cases = ['werkzeugen' => 'werkzeug', 'drehen' => 'drehen', 'fraesen' => 'fraes', 'blaues' => 'blaue', 'kasse' => 'kasse', 'lieferanten' => 'lieferant', 'bauern' => 'bauer'];
        self::assertSame($cases, array_map(Text::stem(...), array_combine(array_keys($cases), array_keys($cases))));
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

    /** 1003 section 2: the console shows what a list query takes, whether the model declares it or not. */
    public function testTheCatalogNamesThePageParametersOfEveryListQuery(): void
    {
        foreach (App::TARGETS as $target) {
            $params = [];
            foreach (json_decode(App::files('manufacturing', $target)['src/Dev/catalog.json'], true)['contexts'] as $context) {
                $params += array_column($context['queries'], 'params', 'name');
            }
            $page = ['name' => 'page', 'type' => 'integer', 'required' => false, 'default' => 1, 'maximum' => null, 'enum' => null];
            self::assertSame([$page, array_replace($page, ['name' => 'pageSize', 'default' => 50, 'maximum' => 200])], $params['list-requests']);
        }
    }
}
