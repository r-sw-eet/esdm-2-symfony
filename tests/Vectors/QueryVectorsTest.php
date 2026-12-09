<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use Esdm\Generator\Tests\Live\App;
use Esdm\Generator\Tests\Live\LiveTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The vectors of the queries, on a real MongoDB through the HTTP routes. */
final class QueryVectorsTest extends LiveTestCase
{
    /** Per query the collection it reads. */
    private const COLLECTIONS = ['find-companies-tuned' => 'rm_companies_tuned'];

    /** One process answers so many requests, below the time one may take. */
    private const CHUNK = 2_000;

    private const ANSWER = <<<'PHP'
    boot();
    $filled = null;
    return array_map(static function (array $i) use ($input, &$filled): array {
        if ($filled !== $i['collection'] . $i['rows']) {
            $filled = $i['collection'] . $i['rows'];
            fill($i['collection'], $input['rows'][$i['rows']]);
        }
        ['status' => $status, 'body' => $body] = get('/listing/' . $i['query'] . ($i['request'] === '' ? '' : '?' . $i['request']));
        if ($status !== 200) {
            return ['error' => $body['error'], 'errorCode' => $body['details']['errorCode'], 'query' => $body['details']['query'] ?? null, 'parameter' => $body['details']['parameter'] ?? null];
        }
        $ids = array_column($body['items'], 'id');
        unset($body['items']);

        return ['value' => ['ids' => $ids] + $body];
    }, $input['requests']);
    PHP;

    // blueprint-test: V.list
    public function testTheAnswersOfLists(): void
    {
        self::answers('list', '0008-query-parameters');
    }

    // blueprint-test: V.search-cases
    public function testTheAnswersOfSearches(): void
    {
        self::answers('search-cases', '0009-search-index');
    }

    // blueprint-test: V.list-product-sample
    public function testTheSampledLists(): void
    {
        $suite = Vectors::load('list-product');
        self::listProduct($suite, $suite['data']['sample']);
    }

    // blueprint-test: V.list-product
    #[Group('full')]
    public function testEveryFilterOrderAndPageOfAList(): void
    {
        $suite = Vectors::load('list-product');
        self::listProduct($suite, self::everyPlace($suite, static fn (): array => $suite['data']['orders'], static fn (): array => $suite['data']['pages']));
    }

    // blueprint-test: V.search-sample
    public function testTheSampledSearches(): void
    {
        $suite = Vectors::load('search');
        self::searchProduct($suite, $suite['data']['sample']);
    }

    // blueprint-test: V.search
    #[Group('full')]
    public function testEverySearch(): void
    {
        $suite = Vectors::load('search');
        $of = static fn (string $part): \Closure => static fn (array $c): array => $suite['data'][$part][$c['input']['query']];
        self::searchProduct($suite, self::everyPlace($suite, $of('orders'), $of('pages')));
    }

    private static function answers(string $name, string $example): void
    {
        $suite = Vectors::load($name);
        $requests = array_map(static fn (array $c): array => self::request($c['input']['query'], $c['input']['request'], $c['input']['rows']), $suite['cases']);
        Vectors::checkAll($suite, self::asked($requests, $suite['data'], $example));
    }

    /**
     * @param array<string, mixed> $suite
     * @param list<array{case: string, order: int, page: int}> $places
     */
    private static function listProduct(array $suite, array $places): void
    {
        $data = $suite['data'];
        $cases = array_column($suite['cases'], null, 'id');
        $wanted = $requests = [];
        foreach ($places as $place) {
            $case = $cases[$place['case']];
            [$order, $page] = [$data['orders'][$place['order']], $data['pages'][$place['page']]];
            $value = $case['expect']['value'];
            $wanted[$case['id'] . ' ' . self::joined($order, $page)] = ['ids' => self::cut($value['ids'][$place['order']], $page, 10), 'total' => $value['total']];
            $requests[] = self::request($case['input']['query'], self::joined($case['input']['filter'], $order, $page));
        }
        [$model] = array_values($data['models']);
        self::judge('list-product', $wanted, self::asked($requests, ['all' => $data['rows']], $model['example'], $model['edits']));
    }

    /**
     * @param array<string, mixed> $suite
     * @param list<array{case: string, order: int, page: int}> $places
     */
    private static function searchProduct(array $suite, array $places): void
    {
        $data = $suite['data'];
        $cases = array_column($suite['cases'], null, 'id');
        $wanted = $requests = [];
        foreach ($places as $place) {
            $case = $cases[$place['case']];
            $query = $case['input']['query'];
            [$order, $page] = [$data['orders'][$query][$place['order']], $data['pages'][$query][$place['page']]];
            $value = $case['expect']['value'];
            $ids = self::cut($value['ids'][$place['order']], $page, 15);
            $near = self::param($order, 'near');
            $want = ['ids' => $ids, 'total' => $value['total']] + (isset($value['facets']) ? ['facets' => $value['facets']] : []);
            if ($near !== null || preg_match('/[\p{L}\p{N}]/u', self::param($case['input']['words'], 'q') ?? '') === 1) {
                $want['hits'] = array_map(static fn (string $id): array => ['matchedIn' => $value['matchedIn'][$id] ?? []] + ($near === null ? [] : ['distance' => $data['distances'][$near][$id]]), $ids);
            }
            $wanted[$case['id'] . ' ' . self::joined($order, $page)] = $want;
            $requests[] = self::request($query, self::joined($case['input']['words'], $case['input']['filter'], $order, $page), str_ends_with($query, '-tuned') ? 'tuned' : 'all');
        }
        $tuned = array_map(static fn (array $row): array => array_intersect_key($row, array_flip($data['tunedFields'])), $data['rows']);
        self::judge('search', $wanted, self::asked($requests, ['all' => $data['rows'], 'tuned' => $tuned], '0009-search-index'));
    }

    /**
     * @param list<array<string, string>> $requests
     * @param array<string, mixed> $rows
     * @param list<array<string, mixed>> $edits
     * @return list<array<string, mixed>>
     */
    private static function asked(array $requests, array $rows, string $example, array $edits = []): array
    {
        $answers = [];
        self::withApp(App::ESDB, static function (App $app) use ($requests, $rows, &$answers): void {
            foreach (array_chunk($requests, self::CHUNK) as $chunk) {
                array_push($answers, ...$app->ask(self::KIT . self::ANSWER, ['rows' => $rows, 'requests' => $chunk]));
            }
        }, $example, $edits);

        return $answers;
    }

    /**
     * @param array<string, mixed> $wanted
     * @param list<array<string, mixed>> $answers
     */
    private static function judge(string $suite, array $wanted, array $answers): void
    {
        self::assertCount(count($answers), $wanted);
        $failures = [];
        foreach (array_keys($wanted) as $n => $id) {
            array_push($failures, ...Vectors::differs((string) $id, $answers[$n], ['value' => $wanted[$id]]));
        }
        Vectors::report($suite, $failures, count($wanted));
    }

    /**
     * @param array<string, mixed> $suite
     * @return list<array{case: string, order: int, page: int}>
     */
    private static function everyPlace(array $suite, \Closure $orders, \Closure $pages): array
    {
        $places = [];
        foreach ($suite['cases'] as $case) {
            foreach (array_keys($orders($case)) as $order) {
                foreach (array_keys($pages($case)) as $page) {
                    $places[] = ['case' => $case['id'], 'order' => $order, 'page' => $page];
                }
            }
        }

        return $places;
    }

    /** @return array{query: string, request: string, rows: string, collection: string} */
    private static function request(string $query, string $request, string $rows = 'all'): array
    {
        return ['query' => $query, 'request' => $request, 'rows' => $rows, 'collection' => self::COLLECTIONS[$query] ?? 'rm_companies'];
    }

    private static function joined(string ...$parts): string
    {
        return implode('&', array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function param(string $request, string $name): ?string
    {
        parse_str($request, $given);

        return isset($given[$name]) ? (string) $given[$name] : null;
    }

    /** @param list<string> $ids @return list<string> */
    private static function cut(array $ids, string $page, int $size): array
    {
        $size = (int) (self::param($page, 'pageSize') ?? $size);

        return array_slice($ids, ((int) (self::param($page, 'page') ?? 1) - 1) * $size, $size);
    }
}
