<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The rows of an older release: how the worker gives them the derived fields of this one, and what the api does meanwhile. */
final class UpgradeTest extends LiveTestCase
{
    private const SEARCH = '0009-search-index';
    private const ROWS = 1_250;

    private const OLDER = <<<'PHP'
    use App\Shared\Rows\ReadTable;
    $rows = rows('rm_companies');
    $table = tables()['rm_companies'];
    $lines = [];
    $upgrade = static function () use ($table, &$lines): void {
        $table->upgrade(static function (string $line) use (&$lines): void { $lines[] = $line; });
    };
    $mark = static fn (): array => rows(ReadTable::MARKS)->findOne(['_id' => 'rm_companies']) ?? [];
    // the columns, a position, and none of the derived fields
    $older = static fn (int $count): array => array_map(static fn (int $n): array => ['id' => sprintf('c%06d', $n), 'slug' => sprintf('c%06d', $n), 'name' => sprintf('Ziegelei c%06d', $n), 'city' => 'Olda', 'district' => 'ML',
        'branchCodes' => ['25'], 'branchTitles' => ['Lager'], 'description' => 'Lohn', 'lat' => 51, 'lng' => 7, 'listedOn' => '2026-01-01', '_position' => 1], range(0, $count - 1));
    $lacking = static fn (): int => $rows->countDocuments(['_sort.name' => ['$exists' => false]]);
    $rowReads = static fn (): int => array_sum(array_map(static fn (array $r): int => $r['collection'] === 'rm_companies' && in_array($r['op'], ['find', 'getMore', 'aggregate'], true) ? count(array_filter($r['docs'], static fn (mixed $doc): bool => is_array($doc) && isset($doc['_position']))) : 0, reads()));

    PHP;

    // blueprint-test: R8-2.matching-mark-reads-no-rows
    #[DataProvider('targets')]
    public function testAStartWhoseMarkMatchesReadsNoRow(string $target): void
    {
        self::assertSame([self::ROWS, 0, 0, true, false], self::upgrade($target, <<<'PHP'
        $rows->insertMany($older($input));
        watchReads();
        $upgrade();
        $first = $rowReads();
        $left = $lacking();
        reads();
        $upgrade();
        return [$first, $left, $rowReads(), $mark()['definition'] === $table->definition(), isset($mark()['upgrading'])];
        PHP, self::ROWS));
    }

    // blueprint-test: R8-2.interrupted-upgrade-goes-on
    #[DataProvider('targets')]
    public function testAnUpgradeThatBrokeOffGoesOnWhereItStopped(string $target): void
    {
        self::assertSame(['broke' => true, 'left' => 250, 'open' => true, 'again' => 250, 'end' => 0, 'logs' => true], self::upgrade($target, <<<'PHP'
        $rows->insertMany($older($input));
        $seen = 0;
        // the third batch never reaches the store
        after('update', 'rm_companies', static function () use (&$seen): void {
            if (++$seen === 2) {
                failMongo(['update'], 1, ['closeConnection' => true, 'appName' => 'kit' . posix_getpid(), 'namespace' => getenv('MONGO_DB') . '.rm_companies']);
            }
        });
        $broke = false;
        try {
            $upgrade();
        } catch (Throwable) {
            $broke = true;
        }
        heal();
        $left = $lacking();
        $open = !isset($mark()['definition']);
        watchReads();
        $upgrade();
        return ['broke' => $broke, 'left' => $left, 'open' => $open, 'again' => $rowReads(), 'end' => $lacking(), 'logs' => count($lines) > 1];
        PHP, self::ROWS));
    }

    // blueprint-test: R8-2.other-definition-is-upgraded
    #[DataProvider('targets')]
    public function testRowsOfAnotherDefinitionAreUpgradedFromTheFirstOneOn(string $target): void
    {
        self::assertSame([0, 3, true], self::upgrade($target, <<<'PHP'
        $rows->insertMany(array_map(static fn (array $r): array => $r + ['_sort' => ['name' => 'other'], '_words' => ['name' => ['other'], 'branchTitles' => [], 'city' => [], 'description' => []], '_second' => new stdClass()], $older(3)));
        tables()['rm_companies_tuned']->upgrade(static fn () => null);
        rows(ReadTable::MARKS)->insertOne(['_id' => 'rm_companies', 'definition' => 'older', 'upgrading' => ['definition' => 'another', 'after' => $rows->findOne(['id' => 'c000002'])['_id']]]);
        $upgrade();
        return [$rows->countDocuments(['_sort.name' => 'other']), count(get('/listing/find-companies?q=ziegelei')['body']['items'] ?? []), $mark()['definition'] === $table->definition()];
        PHP));
    }

    // blueprint-test: R8-2.row-written-meanwhile-is-kept
    #[DataProvider('targets')]
    public function testARowThatAProjectionWritesDuringTheUpgradeIsKept(string $target): void
    {
        self::assertSame([1, 'Hammerwerk', 9, ['hammerwerk'], true, 0], self::upgrade($target, <<<'PHP'
        $rows->insertMany($older(3));
        $data = array_diff_key($older(1)[0], ['_position' => 1]);
        $times = 0;
        before('update', 'rm_companies', static function () use ($data, &$times): void {
            $times++;
            handOver('directory.company.listed', '/company/' . $data['id'], ['name' => 'Hammerwerk'] + $data, 9);
        });
        $upgrade();
        $row = $rows->findOne(['id' => $data['id']]);
        return [$times, $row['name'], $row['_position'], $row['_words']['name'], str_contains($row['_sort']['name'], 'hammerwerk'), $lacking()];
        PHP));
    }

    // blueprint-test: R8-2.two-workers-upgrade-at-once
    #[DataProvider('targets')]
    public function testTwoWorkersMayUpgradeTheSameRowsAtOnce(string $target): void
    {
        self::assertSame(array_fill(0, 2, [0, true, false]), self::upgrade($target, <<<'PHP'
        $rows->insertMany($older($input));
        $pids = array_map(static function (int $n): int {
            $pid = Kit\fork();
            if ($pid === 0) {
                tables()['rm_companies']->upgrade(static fn () => null);
                $mark = rows(ReadTable::MARKS)->findOne(['_id' => 'rm_companies']);
                note(json_encode([rows('rm_companies')->countDocuments(['_sort.name' => ['$exists' => false]]), $mark['definition'] === tables()['rm_companies']->definition(), isset($mark['upgrading'])]));
                posix_kill(posix_getpid(), SIGKILL);
            }

            return $pid;
        }, [1, 2]);
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        return array_map(static fn (string $line): array => json_decode($line, true), noted());
        PHP, self::ROWS));
    }

    // blueprint-test: R8-2.api-waits-for-the-mark
    #[DataProvider('targets')]
    public function testTheApiAnswersStartingUntilTheWorkerHasUpgradedTheRows(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        putenv('DEV_CONSOLE=true');
        $_SERVER['DEV_CONSOLE'] = $_ENV['DEV_CONSOLE'] = 'true';
        $ask = static fn (): array => array_map(static function (array $c): array {
            $answer = Kit\call(...$c);

            return [$answer['status'], $answer['body']['details']['errorCode'] ?? null, $answer['headers']['retry-after'][0] ?? null];
        }, [['GET', '/health'], ['GET', '/health/subscriptions'], ['GET', '/listing/find-companies?q=x'], ['GET', '/listing/no-such-query'], ['POST', '/directory/list-company', []], ['GET', '/_dev/catalog']]);
        $before = $ask();
        boot();
        started();
        return [$before, array_column($ask(), 0)];
        PHP, example: self::SEARCH);
        self::assertSame([[200, null, null], [200, null, null], ...array_fill(0, 4, [503, 'STARTING', '1'])], $got[0]);
        self::assertSame([200, 200, 200], array_slice($got[1], 0, 3));
        self::assertNotContains(503, $got[1]);
    }

    // blueprint-test: R7-7.older-rows-are-upgraded-at-boot
    #[DataProvider('targets')]
    public function testRowsOfAnOlderReleaseAreUpgradedAtTheFirstBootOnly(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $state = self::KIT . <<<'PHP'
            $names = ['rm_companies', 'rm_companies_tuned'];
            $state = static function () use ($names): array {
                $all = [];
                foreach ($names as $name) {
                    $indexes = array_map(static fn ($i): string => json_encode([$i->getKey(), $i->isUnique()]), iterator_to_array(rows($name)->listIndexes()));
                    sort($indexes);
                    $words = array_column(iterator_to_array(rows($name . '_vocabulary')->find(['_id' => ['$type' => 'string']], ['sort' => ['_id' => 1]])), '_id');
                    $all[$name] = [iterator_to_array(rows($name)->find([], ['sort' => ['id' => 1], 'projection' => ['_id' => 0]])), $indexes, $words];
                }
                $all['answers'] = array_map(static fn (string $r): mixed => get('/listing/' . $r)['body'], ['find-companies?q=hammerwerk', 'find-companies?q=glasblaser', 'find-companies?q=ziegelei', 'find-companies?sort=name', 'find-companies-tuned?q=ziegeleien']);

                return $all;
            };

            PHP;
            $before = $app->ask($state . <<<'PHP'
            boot();
            foreach (['Ziegelei', 'Hammerwerk', 'Glasbläser'] as $n => $name) {
                handOver('directory.company.listed', '/company/c' . $n, ['id' => 'c' . $n, 'slug' => 'c' . $n, 'name' => $name, 'city' => 'Olda', 'district' => 'ML', 'branchCodes' => ['25'], 'branchTitles' => ['Lager'], 'description' => 'Lohn', 'lat' => 51, 'lng' => 7, 'listedOn' => '2026-01-01'], $n + 1);
            }
            $now = $state();
            foreach ($names as $name) {
                rows($name)->updateMany([], ['$unset' => ['_sort' => '', '_words' => '', '_second' => '']]);
                rows($name)->dropIndexes();
                rows($name . '_vocabulary')->drop();
            }
            rows('derived_fields')->drop();
            return $now;
            PHP);
            self::assertSame([1, 1, 1, 3, 1], array_map(static fn (array $a): int => count($a['items']), $before['answers']));
            self::assertEquals($before, $app->ask($state . "boot();\nreturn \$state();"));
            $second = $app->ask($state . <<<'PHP'
            $writes = [];
            foreach ($names as $name) {
                foreach (['insert', 'update', 'delete', 'findAndModify'] as $write) {
                    foreach ([$name, $name . '_vocabulary', $name . '_deleted'] as $collection) {
                        before($write, $collection, static function () use (&$writes, $write, $collection): void { $writes[] = $write . ' ' . $collection; }, 0);
                    }
                }
            }
            boot();
            return [$writes, $state()];
            PHP);
            self::assertEquals([[], $before], $second);
        }, self::SEARCH);
    }

    // blueprint-test: R7-7.older-rows-are-upgraded-at-boot
    #[DataProvider('targets')]
    public function testColumnsUnderTheirOldNamesAreRenamed(string $target): void
    {
        self::assertEquals([[['id' => 'a', 'branchCodes' => ['25'], 'listedOn' => '2026-01-01', '_position' => 1]], ['a'], false], self::upgrade($target, <<<'PHP'
        $rows->insertOne(['id' => 'a', 'branch_codes' => ['25'], 'listed_on' => '2026-01-01', '_position' => 1]);
        $rows->createIndex(['branch_codes' => 1]);
        boot();
        $old = array_filter(iterator_to_array($rows->listIndexes()), static fn ($i): bool => isset($i->getKey()['branch_codes']));
        return [iterator_to_array($rows->find([], ['projection' => ['_id' => 0, '_sort' => 0, '_words' => 0, '_second' => 0]])), array_column(get('/listing/find-companies?branch=25')['body']['items'], 'id'), $old !== []];
        PHP));
    }

    // blueprint-test: R12-2.upgrade-of-large-rows-ends
    #[DataProvider('targets')]
    public function testAnUpgradeOfLargeRowsEnds(string $target): void
    {
        $path = 'src/Shared/Query/QueryEngine.php';
        $noted = preg_replace('/public static function reindex\([^\n]*\): array\n    \{\n/', "$0        (\$GLOBALS['derives'] ?? static fn () => null)();\n", App::files(self::SEARCH, $target)[$path], -1, $count);
        self::assertSame(1, $count);
        $got = self::inApp($target, self::OLDER . <<<'PHP'
        ini_set('memory_limit', '-1');
        Kit\boot();
        started();
        rows(ReadTable::MARKS)->deleteOne(['_id' => 'rm_companies']);
        $large = substr(implode(' ', array_map(static fn (int $n): string => sprintf('lagerplatz%05d', $n), range(0, 24_999))), 0, 399_980);
        foreach ($older(60) as $n => $row) {
            $rows->insertOne(['description' => $large . ' kennwort' . $n] + $row);
        }
        $derived = 0;
        $atWrite = [];
        $GLOBALS['derives'] = static function () use (&$derived): void { $derived++; };
        before('update', 'rm_companies', static function () use (&$derived, &$atWrite): void { $atWrite[] = $derived; }, 0);
        $upgrade();
        $GLOBALS['derives'] = null;
        heal();
        $bytes = $rows->aggregate([['$group' => ['_id' => null, 'bytes' => ['$sum' => ['$bsonSize' => '$_words']]]]])->toArray()[0]['bytes'];
        $found = get('/listing/find-companies?q=kennwort59');
        return [$derived, ($atWrite[0] ?? 60) < 60, $bytes > 16 * 1024 * 1024, $rows->countDocuments(['$or' => [['_words' => ['$exists' => false]], ['_sort.name' => ['$exists' => false]]]]),
            $mark()['definition'] === $table->definition(), isset($mark()['upgrading']), $found['status'], $found['body']['items'][0]['id'] ?? null];
        PHP, example: self::SEARCH, files: [$path => $noted]);
        self::assertSame([60, true, true, 0, true, false, 200, 'c000059'], $got);
    }

    private static function upgrade(string $target, string $body, mixed $input = null): mixed
    {
        return self::inApp($target, self::OLDER . $body, $input, self::SEARCH);
    }
}
