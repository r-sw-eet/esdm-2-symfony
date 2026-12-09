<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use Esdm\Generator\Tests\Vectors\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Lists and rows of a generated app on a real MongoDB. */
final class ListTest extends LiveTestCase
{
    private const DIRECTORY = '0008-query-parameters';

    private const LIST = <<<'PHP'
    use App\Shared\Query\Text;
    $company = static fn (string $id, array $over = []): array => $over + ['id' => $id, 'slug' => $id, 'name' => 'Firma ' . $id, 'district' => 'ML', 'branchCodes' => [], 'listedOn' => '2026-01-01'];
    $listed = static fn (int $n, string $id, array $over = []) => handOver('directory.company.listed', '/company/' . $id, $company($id, $over), $n);
    $renamed = static fn (int $n, string $id, string $name) => handOver('directory.company.renamed', '/company/' . $id, ['id' => $id, 'name' => $name], $n);
    $ask = static function (string $query, string $request): array {
        $answer = get('/listing/' . $query . ($request === '' ? '' : '?' . $request));

        return $answer['status'] === 200 ? ['ids' => array_column($answer['body']['items'], 'id'), 'total' => $answer['body']['total']] : [$answer['status'], $answer['body']];
    };
    /** The answer of a list as 0008 states it, worked out over all rows. */
    $scan = static function (array $rows, string $request, string $sort, int $size): array {
        $given = [];
        foreach ($request === '' ? [] : explode('&', $request) as $pair) {
            [$name, $value] = explode('=', $pair);
            $given[$name][] = $value;
        }
        $one = static fn (string $name, mixed $else): mixed => $given[$name][0] ?? $else;
        $hits = array_values(array_filter($rows, static fn (array $r): bool => (!isset($given['districts']) || in_array($r['district'], $given['districts'], true))
            && (!isset($given['branch']) || in_array($given['branch'][0], $r['branchCodes'], true))
            && (!isset($given['branches']) || array_intersect($r['branchCodes'], $given['branches']) !== [])));
        $sort = $one('sort', $sort);
        usort($hits, static fn (array $a, array $b): int => match ($sort) {
            'name' => strcmp(Text::sortCopy($a['name']), Text::sortCopy($b['name'])) ?: strcmp($a['name'], $b['name']),
            '-listedOn' => strcmp($b['listedOn'], $a['listedOn']),
            default => 0,
        } ?: strcmp($a['id'], $b['id']));
        $size = (int) $one('pageSize', $size);

        return ['ids' => array_column(array_slice($hits, ((int) $one('page', 1) - 1) * $size, $size), 'id'), 'total' => count($hits)];
    };
    boot();

    PHP;

    // blueprint-test: R3-7.query-refusals-name-code-query-and-parameter
    #[DataProvider('targets')]
    public function testARefusedParameterIsNamedWithItsCodeAndItsQuery(string $target): void
    {
        $got = self::list($target, "return array_map(static fn (string \$request): array => array_slice(get('/listing/find-companies?' . \$request), 0, 2), ['page=two', 'district=ML']);");
        foreach ([['INVALID_PARAMETER', 'page'], ['UNKNOWN_PARAMETER', 'district']] as $n => [$code, $parameter]) {
            self::assertNotSame('', $got[$n]['body']['message']);
            unset($got[$n]['body']['message']);
            self::assertSame(['status' => 400, 'body' => ['error' => 'INVALID_INPUT', 'details' => ['errorCode' => $code, 'query' => 'find-companies', 'parameter' => $parameter]]], $got[$n]);
        }
    }

    // blueprint-test: S3-rows.list-is-filtered-and-cut-in-the-store
    #[DataProvider('targets')]
    public function testAListIsFilteredAndCutInTheStore(string $target): void
    {
        $got = self::list($target, <<<'PHP'
        $rows = array_map(static fn (int $i): array => $company(sprintf('c%03d', $i), ['district' => ['ML', 'SP', 'OQ'][$i % 3], 'branchCodes' => $i % 40 === 7 ? ['X', 'Y'] : ($i % 5 === 0 ? ['Y'] : ['Z'])]), range(0, 199));
        fill('rm_companies', $rows);
        watchReads();
        return array_map(static function (string $request) use ($ask, $scan, $rows): array {
            $answer = $ask('find-companies', $request);
            $left = 0;
            foreach (reads() as $read) {
                foreach ($read['collection'] === 'rm_companies' ? $read['docs'] : [] as $doc) {
                    // a page may come as one document or as one per row
                    $left += isset($doc['items']) && array_is_list($doc['items']) ? count($doc['items']) : (isset($doc['items']) || !isset($doc['total']) ? 1 : 0);
                }
            }

            return [$request, $answer === $scan($rows, $request, 'name', 15), $answer['total'], $left];
        }, ['branch=X', 'branches=X&branches=Y', 'branches=X&branches=Y&districts=ML&page=2', 'page=2']);
        PHP);
        self::assertSame([
            ['branch=X', true, 5, 5],
            ['branches=X&branches=Y', true, 45, 15],
            ['branches=X&branches=Y&districts=ML&page=2', true, 15, 0],
            ['page=2', true, 200, 15],
        ], $got);
    }

    // blueprint-test: S3-rows.list-answers-like-a-scan-for-every-combination
    #[Group('full')]
    #[DataProvider('targets')]
    public function testEveryCombinationOfFilterOrderAndPageAnswersLikeAScan(string $target): void
    {
        $data = Vectors::load('list')['data'];
        $got = self::list($target, <<<'PHP'
        $given = static fn (string $name, array $values): array => ['', ...array_map(static fn (string|int $v): string => $name . '=' . $v, $values)];
        $differ = [];
        $asked = 0;
        foreach ($input as $name => $rows) {
            fill('rm_companies', $rows);
            $requests = [[]];
            foreach ([$given('districts', ['ML', 'SP&districts=OQ', 'XX']), $given('branch', ['CT-1', 'CT-3', 'nothing']), $given('branches', ['CT-1', 'CT-2&branches=CT-3']), $given('sort', ['name', '-listedOn']), $given('page', [1, 2, 5]), $given('pageSize', [1, 3, 50])] as $choices) {
                $next = [];
                foreach ($requests as $parts) {
                    foreach ($choices as $choice) {
                        $next[] = [...$parts, $choice];
                    }
                }
                $requests = $next;
            }
            $all = array_map(static fn (array $parts): array => ['find-companies', $parts, 'name', 15], $requests);
            foreach ($given('districts', ['ML', 'SP&districts=OQ', 'XX']) as $d) {
                foreach ($given('pageSize', [1, 7, 5000]) as $n) {
                    $all[] = ['map-companies', [$d, $n], '', 5000];
                }
            }
            foreach ($all as [$query, $parts, $sort, $size]) {
                $request = implode('&', array_filter($parts));
                $asked++;
                if (($answer = $ask($query, $request)) !== ($want = $scan($rows, $request, $sort, $size))) {
                    $differ[] = [$name, $query, $request, $answer, $want];
                }
            }
            foreach ($rows as $row) {
                $body = get('/listing/get-company-by-slug?slug=' . rawurlencode($row['slug']))['body'];
                if ($body['total'] !== 1 || $body['items'] != [$row]) {
                    $differ[] = [$name, $row['slug'], $body];
                }
            }
        }
        return ['differ' => array_slice($differ, 0, 5), 'asked' => $asked];
        PHP, $data);
        self::assertSame(['differ' => [], 'asked' => 3 * (4 * 4 * 3 * 3 * 4 * 4 + 4 * 4)], $got);
    }

    // blueprint-test: S3-rows.page-and-total-are-one-read
    #[DataProvider('targets')]
    public function testPageAndTotalFitTogetherWhileRowsArrive(string $target): void
    {
        $got = self::list($target, <<<'PHP'
        fill('rm_companies', array_map(static fn (int $i): array => $company('c' . $i), range(0, 4)));
        $n = 5;
        foreach (['find', 'aggregate', 'count'] as $read) {
            after($read, 'rm_companies', static function () use (&$n, $company): void {
                rows('rm_companies')->insertOne($company('c' . $n++) + ['_position' => $n]);
            });
        }
        $seen = [];
        for ($i = 0; $i < 20; $i++) {
            $answer = $ask('find-companies', 'pageSize=50');
            $seen[] = [count($answer['ids']), $answer['total']];
        }
        return $seen;
        PHP);
        self::assertCount(20, $got);
        self::assertSame(5, $got[0][1]);
        self::assertGreaterThanOrEqual(24, $got[19][1]);
        foreach ($got as [$items, $total]) {
            self::assertSame($items, $total);
        }
    }

    // blueprint-test: S3-rows.row-without-position-takes-the-next-event
    #[DataProvider('targets')]
    public function testARowWithoutAPositionTakesTheNextEvent(string $target): void
    {
        self::assertSame(['Neu', 4, 1], self::list($target, <<<'PHP'
        rows('rm_companies')->insertOne($company('c1'));
        $renamed(4, 'c1', 'Neu');
        $row = rows('rm_companies')->findOne(['id' => 'c1']);
        return [$row['name'], $row['_position'], rows('rm_companies')->countDocuments()];
        PHP));
    }

    // blueprint-test: R7-17.absent-parameter-skips-the-literal-comparison
    #[DataProvider('targets')]
    public function testAnAbsentParameterSkipsItsComparisonWithALiteral(string $target): void
    {
        $data = Vectors::load('list-product')['data'];
        $model = $data['models']['directory'];
        $got = self::inApp($target, self::LIST . <<<'PHP'
        fill('rm_companies', $input);
        $refused = get('/listing/filter-companies?size=medium');
        $small = $ask('filter-companies', 'pageSize=24&size=small')['ids'];
        sort($small);
        return [count($ask('filter-companies', 'pageSize=24')['ids']), $small, [$refused['status'], $refused['body']['details']['errorCode'], $refused['body']['details']['parameter']]];
        PHP, $data['rows'], example: $model['example'], edits: $model['edits']);
        $small = array_column(array_filter($data['rows'], static fn (array $r): bool => $r['staff'] < 50), 'id');
        sort($small);
        self::assertTrue($small !== [] && count($small) < 24);
        self::assertSame([24, $small, [400, 'INVALID_PARAMETER', 'size']], $got);
    }

    // blueprint-test: P1001-2.row-keeps-its-newest-position
    #[DataProvider('targets')]
    public function testAnOlderEventHandledAgainDoesNotSetARowBack(string $target): void
    {
        self::assertSame([true, true, true, 5, 'Neu', 1], self::list($target, <<<'PHP'
        $row = static fn (): array => rows('rm_companies')->findOne(['id' => 'c1'], ['projection' => ['_id' => 0]]);
        $listed(5, 'c1', ['name' => 'Neu']);
        $before = $row();
        $seen = [];
        $listed(3, 'c1', ['name' => 'Alt']);
        $seen[] = $row() === $before;
        $renamed(3, 'c1', 'Alt');
        $seen[] = $row() === $before;
        App\Shared\Rows\Rows::delete(rows('rm_companies'), 'id', 'c1', 3, rows('rm_companies_deleted'));
        $seen[] = $row() === $before;
        return [...$seen, $row()['_position'], $row()['name'], rows('rm_companies')->countDocuments()];
        PHP));
    }

    private const USER = <<<'PHP'
    $registered = static fn (int $n, string $email) => handOver('accounts.user.registered', '/user/u1', ['id' => 'u1', 'email' => $email, 'name' => 'Uwe'], $n);
    $removed = static fn (int $n) => handOver('accounts.user.removed', '/user/u1', ['id' => 'u1', 'email' => 'one@x'], $n);
    $row = static fn (): ?string => rows('rm_users')->findOne(['id' => 'u1'])['email'] ?? null;
    boot();

    PHP;

    // blueprint-test: R7-6.deleted-row-stays-deleted
    #[DataProvider('targets')]
    public function testADeletedRowStaysDeletedWhenItsInsertIsHandledAgain(string $target): void
    {
        $got = self::users($target, <<<'PHP'
        $registered(1, 'one@x');
        $seen = [$row()];
        foreach ([fn () => $removed(2), fn () => $registered(1, 'one@x'), fn () => $removed(2)] as $event) {
            $event();
            $seen[] = $row();
        }
        $kept = [];
        foreach (database()->listCollectionNames() as $name) {
            foreach ($name === App\Shared\Rows\ReadTable::MARKS ? [] : rows($name)->find() as $doc) {
                $kept[] = $doc;
            }
        }
        $young = abs(time() - strtotime($kept[0]['at'])) < 60;
        unset($kept[0]['at']);
        return [$seen, $kept, $young];
        PHP);
        self::assertSame([['one@x', null, null, null], [['_id' => 'u1', 'position' => 2]], true], $got);
    }

    // blueprint-test: R7-6.newer-insert-writes-again
    #[DataProvider('targets')]
    public function testANewerInsertWritesADeletedRowAgain(string $target): void
    {
        self::assertSame(['three@x', 'three@x'], self::users($target, <<<'PHP'
        $registered(1, 'one@x');
        $removed(2);
        $registered(1, 'one@x');
        $removed(2);
        $registered(3, 'three@x');
        $seen = [$row()];
        $registered(1, 'one@x');
        return [...$seen, $row()];
        PHP));
    }

    // blueprint-test: R7-6.racing-delete-wins
    #[DataProvider('targets')]
    public function testADeleteHandledWhileAnOlderInsertIsWrittenWins(string $target): void
    {
        // the delete comes between the first look of the insert at the deletes and its write
        self::assertSame([1, null], self::users($target, <<<'PHP'
        $raced = 0;
        before('findAndModify', 'rm_users', static function () use (&$raced, $removed): void {
            $raced++;
            $removed(2);
        });
        $registered(1, 'one@x');
        return [$raced, $row()];
        PHP));
    }

    // blueprint-test: R8-10.redelivered-insert-removes-a-leftover-row
    #[DataProvider('targets')]
    public function testARedeliveredInsertRemovesTheRowACrashLeftBehind(string $target): void
    {
        self::assertSame([null], self::users($target, <<<'PHP'
        $removed(2);
        // a worker ended between its write of the insert and its second look at the deletes
        rows('rm_users')->insertOne(['id' => 'u1', 'email' => 'one@x', 'name' => 'Uwe', '_position' => 1]);
        $registered(1, 'one@x');
        return [$row()];
        PHP));
    }

    // blueprint-test: R8-10.old-deletes-are-forgotten
    #[DataProvider('targets')]
    public function testTheWorkerForgetsDeletesOlderThanADayAndBelowTheCursor(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $app->ask(self::KIT . <<<'PHP'
            boot();
            for ($n = 1; $n <= 8; $n++) {
                append('/user/w' . $n, 'accounts.user.registered', ['id' => 'w' . $n, 'email' => $n . '@x', 'name' => 'W', 'status' => 'active']);
            }
            started();
            $done = (int) events()[5]->id;
            rows('subscriptions')->updateOne(['_id' => 'users_1'], ['$set' => ['position' => $done]]);
            $at = static fn (int $ago): string => gmdate('Y-m-d\TH:i:s', time() - $ago) . '.000Z';
            rows('rm_users_deleted')->insertMany([
                ['_id' => 'old', 'position' => $done - 1, 'at' => $at(86_460)],
                ['_id' => 'young', 'position' => $done - 1, 'at' => $at(85_800)],
                ['_id' => 'ahead', 'position' => $done + 100, 'at' => $at(86_460)],
            ]);
            PHP);
            $worker = $app->worker();
            try {
                $got = $app->ask(self::KIT . <<<'PHP'
                $left = static fn (): array => array_column(iterator_to_array(rows('rm_users_deleted')->find([], ['sort' => ['_id' => 1]])), '_id');
                until(static fn (): bool => !in_array('old', $left(), true));
                usleep(300_000);
                return $left();
                PHP);
                self::assertSame(['ahead', 'young'], $got, $worker->log());
            } finally {
                $worker->stop();
            }
        }, '0007-dynamic-consistency-boundary');
    }

    // blueprint-test: R8-13.deep-near-page-answers
    #[DataProvider('targets')]
    public function testADeepPageOfTheNearestRowsAnswers(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        $name = str_repeat('x', 40);
        for ($from = 0; $from < 210_000; $from += 10_000) {
            rows('rm_companies')->insertMany(array_map(static fn (int $i): array => ['id' => sprintf('c%s%06d', $name, $i), 'name' => $name, 'lat' => 51 + $i / 1_000_000, 'lng' => 7, 'city' => 'Olda', 'district' => 'ML', 'branchCodes' => [], 'branchTitles' => [], '_position' => 1], range($from, $from + 9_999)));
        }
        return array_map(static function (int $page): array {
            $answer = get('/listing/find-companies?near=51,7&sort=distance&pageSize=50&page=' . $page);

            return [$answer['status'], $answer['body']['total'] ?? $answer['body'], array_map(static fn (array $r): int => (int) substr($r['id'], 41), $answer['body']['items'] ?? [])];
        }, [1, 4000]);
        PHP, example: '0009-search-index');
        self::assertSame([[200, 210_000, range(0, 49)], [200, 210_000, range(199_950, 199_999)]], $got);
    }

    private static function list(string $target, string $body, mixed $input = null): mixed
    {
        return self::inApp($target, self::LIST . $body, $input, self::DIRECTORY);
    }

    private static function users(string $target, string $body): mixed
    {
        return self::inApp($target, self::USER . $body, example: '0007-dynamic-consistency-boundary');
    }
}
