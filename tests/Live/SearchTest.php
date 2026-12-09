<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use Esdm\Generator\Tests\Vectors\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The search of a generated app and the vocabulary behind it, on a real MongoDB. */
final class SearchTest extends LiveTestCase
{
    private const COMPANIES = <<<'PHP'
    $company = static fn (string $id, string $name, array $over = []): array => $over + ['id' => $id, 'slug' => $id, 'name' => $name, 'city' => 'Olda', 'district' => 'ML', 'branchCodes' => ['25'],
        'branchTitles' => ['Lager'], 'description' => 'Lohnfertigung', 'lat' => 51, 'lng' => 7, 'listedOn' => '2026-01-01'];
    $listed = static fn (string $id, string $name) => append('/company/' . $id, 'directory.company.listed', $company($id, $name));
    $renamed = static fn (string $id, string $name) => append('/company/' . $id, 'directory.company.renamed', ['id' => $id, 'name' => $name]);
    $applyListed = static fn (int $n, string $id, string $name, array $over = []) => handOver('directory.company.listed', '/company/' . $id, $company($id, $name, $over), $n);
    $applyRenamed = static fn (int $n, string $id, string $name) => handOver('directory.company.renamed', '/company/' . $id, ['id' => $id, 'name' => $name], $n);
    $vocabulary = static fn (): array => array_column(iterator_to_array(rows('rm_companies_vocabulary')->find(['_id' => ['$type' => 'string']], ['sort' => ['_id' => 1]])), '_id');
    $equal = static function () use ($vocabulary): bool {
        $words = [];
        foreach (rows('rm_companies')->find() as $row) {
            foreach ([$row['_words'] ?? [], $row['_second'] ?? []] as $part) {
                foreach ($part as $list) {
                    array_push($words, ...$list);
                }
            }
        }
        $words = array_values(array_unique($words));
        sort($words, SORT_STRING);

        return $words !== [] && $words === $vocabulary();
    };
    $search = static function (string $request): array {
        $answer = get('/listing/find-companies?' . $request);

        return $answer['status'] === 200 ? $answer['body'] : throw new RuntimeException(json_encode($answer));
    };
    $found = static fn (string $q): array => array_column($search('q=' . $q)['items'], 'id');
    $settled = static function (): void {
        $all = events();
        $last = (int) end($all)->id;
        until(static fn (): bool => (stored()->load('companies_1') ?? -1) >= $last, 60_000);
    };

    PHP;

    // blueprint-test: S3-query.vocabulary-equals-the-words-of-the-rows
    #[DataProvider('targets')]
    public function testTheVocabularyIsTheSetOfWordsOfTheRows(string $target): void
    {
        self::withApp($target, static function (App $app): void {
            $first = $app->ask(self::KIT . self::COMPANIES . <<<'PHP'
            boot();
            started();
            $pid = feed('companies_1');
            $seen = [];
            $step = static function (string ...$qs) use (&$seen, $settled, $equal, $found): void {
                $settled();
                $seen[] = [$equal(), ...array_map($found, $qs)];
            };
            $listed('a', 'Hammerwerk');
            $listed('b', 'Zahnrad');
            $listed('c', 'Ziegelei');
            $step('hammerwerk');
            $listed('a', 'Hammerwerk');
            $step('hammerwerk');
            $renamed('b', 'Kupferschmied');
            $step('kupferschmied', 'zahnrad');
            $renamed('b', 'Brauhaus');
            $step('brauhaus', 'kupferschmied');
            stop($pid);
            return $seen;
            PHP);
            self::assertSame([[true, ['a']], [true, ['a']], [true, ['b'], []], [true, ['b'], []]], $first);
            $restarted = $app->ask(self::KIT . self::COMPANIES . <<<'PHP'
            rows('rm_companies_vocabulary')->insertOne(['_id' => 'geisterwort']);
            rows('rm_companies_vocabulary')->deleteOne(['_id' => 'hammerwerk']);
            boot();
            $renamed('c', 'Glasbläser');
            $pid = feed('companies_1');
            $settled();
            stop($pid);
            return [$equal(), $found('glasblaeser'), $found('glasblaser'), $found('ziegelei'), $found('hammerwerk'), in_array('geisterwort', $vocabulary(), true)];
            PHP);
            self::assertSame([true, ['c'], ['c'], [], ['a'], false], $restarted);
        }, '0009-search-index');
    }

    // blueprint-test: S3-query.vocabulary-holds-under-parallel-renames
    #[Group('full')]
    #[DataProvider('targets')]
    public function testManyCompaniesRenamedSideBySideKeepTheVocabularyRight(string $target): void
    {
        $got = self::search($target, <<<'PHP'
        boot();
        started();
        $pool = ['Amboss', 'Bohrer', 'Cutter', 'Dreher', 'Eisen', 'Feile', 'Gewinde'];
        for ($i = 0; $i < 40; $i++) {
            $listed('c' . $i, $pool[$i % 7]);
        }
        for ($round = 0; $round < 11; $round++) {
            for ($i = 0; $i < 40; $i++) {
                $renamed('c' . $i, $pool[($i + $round * 3) % 7] . ' ' . ($round === 10 ? 'Letzte' . $i : 'Runde' . $round . $i % 3));
            }
        }
        $last = (int) events('directory.company.renamed')[439]->id;
        $pid = feed('companies_1');
        $searched = $failed = 0;
        $until = microtime(true) + 60;
        while ((stored()->load('companies_1') ?? -1) < $last && microtime(true) < $until) {
            foreach ($pool as $q) {
                $searched++;
                $failed += get('/listing/find-companies?q=' . $q)['status'] === 200 ? 0 : 1;
            }
        }
        stop($pid);
        $rows = iterator_to_array(rows('rm_companies')->find());
        $final = array_filter($rows, static fn (array $r): bool => str_ends_with($r['name'], 'Letzte' . substr($r['id'], 1)));
        return ['failed' => $failed, 'searched' => $searched > 0, 'equal' => $equal(), 'rows' => count($rows), 'ids' => count(array_unique(array_column($rows, 'id'))), 'final' => count($final),
            'old' => array_values(array_filter($vocabulary(), static fn (string $w): bool => str_starts_with($w, 'runde'))), 'found' => $found('letzte7')[0]];
        PHP);
        self::assertSame(['failed' => 0, 'searched' => true, 'equal' => true, 'rows' => 40, 'ids' => 40, 'final' => 40, 'old' => [], 'found' => 'c7'], $got);
    }

    private const RANDOM_FAILURES = <<<'PHP'
    boot();
    $pool = ['Amboss', 'Bohrer', 'Cutter', 'Dreher', 'Eisen'];
    $drawn = static function (int $seed): Closure {
        $x = $seed;
        $pick = static function (int $n) use (&$x): int { $x = ($x * 48271) % 2147483647; return $x % $n; };
        for ($i = 0; $i < 10; $i++) {
            $pick(1);
        }

        return $pick;
    };
    // a call that never reaches the store; the calls of a lane whose answer is lost are drawn by the lane itself
    $server = new MongoDB\Client(getenv('MONGO_URL'), ['appName' => 'faults']);
    $server->selectDatabase('admin')->command(['configureFailPoint' => 'failCommand', 'mode' => ['activationProbability' => 1 / 12], 'data' => ['failCommands' => ['update', 'delete', 'insert', 'find', 'findAndModify'], 'closeConnection' => true, 'appName' => 'lane']]);
    $lane = static function (int $seed, array $writes) use ($drawn, $company): void {
        $pick = $drawn($seed);
        // the driver throws what a subscriber throws once the command is done: its answer is lost
        $lossy = new class($pick) implements MongoDB\Driver\Monitoring\CommandSubscriber {
            public function __construct(private readonly Closure $pick)
            {
            }

            public function commandStarted(MongoDB\Driver\Monitoring\CommandStartedEvent $event): void
            {
            }

            public function commandSucceeded(MongoDB\Driver\Monitoring\CommandSucceededEvent $event): void
            {
                if (in_array($event->getCommandName(), ['update', 'delete', 'insert', 'find', 'findAndModify'], true) && ($this->pick)(12) === 0) {
                    throw new RuntimeException('the answer is lost');
                }
                usleep(($this->pick)(2) * 1000);
            }

            public function commandFailed(MongoDB\Driver\Monitoring\CommandFailedEvent $event): void
            {
            }
        };
        $client = new MongoDB\Client(getenv('MONGO_URL'), ['appName' => 'lane', 'retryReads' => false, 'retryWrites' => false]);
        $client->getManager()->addSubscriber($lossy);
        $projector = new App\Listing\ReadModel\CompaniesProjector($client->selectDatabase(getenv('MONGO_DB')));
        foreach ($writes as ['n' => $n, 'id' => $id, 'again' => $again, 'name' => $name]) {
            $event = storeEvent('directory.company.' . ($again ? 'listed' : 'renamed'), '/company/' . $id, $again ? $company($id, $name) : ['id' => $id, 'name' => $name], $n);
            while (true) {
                try {
                    $projector->projectCompanies($event);
                    break;
                } catch (Throwable $e) {
                    if (!App\Shared\Subscription\Failure::isTransient($e) && $e->getMessage() !== 'the answer is lost') {
                        note($seed . ' ' . $e::class . ' ' . $e->getMessage());
                        break;
                    }
                }
            }
        }
    };
    $broken = [];
    foreach ($input as $seed) {
        $pick = $drawn($seed);
        rows('rm_companies')->deleteMany([]);
        rows('rm_companies_vocabulary')->deleteMany(['_id' => ['$type' => 'string']]);
        rows('rm_companies_vocabulary')->updateOne(['_id' => 0], ['$inc' => ['version' => 1]], ['upsert' => true]);
        $n = 0;
        $pids = $final = [];
        foreach (['a', 'b', 'c'] as $at => $id) {
            $writes = [];
            for ($i = 0; $i < 5; $i++) {
                $writes[] = ['n' => ++$n, 'id' => $id, 'again' => $i === 0 || $pick(4) === 0, 'name' => $pool[$pick(5)] . ' ' . $pool[$pick(5)]];
            }
            $final[$id] = $writes[4]['name'];
            $pid = Kit\fork();
            if ($pid === 0) {
                try {
                    $lane($seed * 3 + $at, $writes);
                } catch (Throwable $e) {
                    note($seed . ' ' . $e);
                }
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $names = array_column(iterator_to_array(rows('rm_companies')->find([], ['sort' => ['id' => 1]])), 'name', 'id');
        $right = $names === $final && $equal();
        foreach ($pool as $q) {
            $ids = $found($q);
            sort($ids);
            $right = $right && $ids === array_keys(array_filter($names, static fn (string $name): bool => str_contains($name, $q)));
        }
        if (!$right) {
            $broken[] = $seed;
        }
    }
    $server->selectDatabase('admin')->command(['configureFailPoint' => 'failCommand', 'mode' => 'off']);
    return [$broken, noted()];
    PHP;

    // blueprint-test: S3-query.vocabulary-holds-under-random-failures
    #[Group('full')]
    #[DataProvider('targets')]
    public function testTheVocabularyHoldsUnderRandomFailures(string $target): void
    {
        $one = (string) getenv('ESDM_TEST_SEED');
        self::withApp($target, static function (App $app) use ($one): void {
            foreach (array_chunk($one === '' ? range(1, 400) : [(int) $one], 20) as $seeds) {
                self::assertSame([[], []], $app->ask(self::KIT . self::COMPANIES . self::RANDOM_FAILURES, $seeds), 'the first list holds the failing seeds; run one with ESDM_TEST_SEED');
            }
        }, '0009-search-index');
    }

    // blueprint-test: S3-query.vocabulary-is-read-once-per-version
    #[DataProvider('targets')]
    public function testASearchReadsTheVocabularyOncePerVersion(string $target): void
    {
        self::assertSame([[1, 0, ['a']], [0, 0, ['a']], [1, 0, ['a']]], self::search($target, <<<'PHP'
        boot();
        $applyListed(1, 'a', 'Hammer Werk');
        $applyListed(2, 'b', 'Zahnrad');
        watchReads();
        $round = static function (int $times, string $q) use ($found): array {
            reads();
            $ids = [];
            for ($i = 0; $i < $times; $i++) {
                $ids[] = implode(',', $found($q));
            }
            $reads = reads();

            return [
                count(array_filter($reads, static fn (array $r): bool => $r['op'] === 'find' && $r['collection'] === 'rm_companies_vocabulary' && !isset($r['command']['singleBatch']))),
                count(array_filter($reads, static fn (array $r): bool => preg_match('/distinct.*_(words|second)|_unwind.*_words/', json_encode($r['command'])) === 1)),
                array_values(array_unique($ids)),
            ];
        };
        $first = $round(5, 'hammer');
        $applyRenamed(3, 'a', 'Werk Hammer');
        $same = $round(2, 'hammer');
        $applyRenamed(4, 'a', 'Werk Amboss');
        return [$first, $same, $round(2, 'amboss')];
        PHP));
    }

    // blueprint-test: S3-query.refused-row-write-changes-no-words
    #[DataProvider('targets')]
    public function testAWriteThePositionGuardRefusesAddsNoWords(string $target): void
    {
        self::assertSame([true, 5, 'Neuwort', ['neuwort']], self::search($target, <<<'PHP'
        boot();
        $applyListed(2, 'a', 'Altwort');
        $applyRenamed(5, 'a', 'Neuwort');
        $state = static fn (): array => [rows('rm_companies')->findOne(['id' => 'a'], ['projection' => ['_id' => 0]]), $vocabulary()];
        $before = $state();
        $applyRenamed(3, 'a', 'Altwort');
        $applyListed(3, 'a', 'Altwort');
        $after = $state();
        return [$before === $after, $after[0]['_position'], $after[0]['name'], array_values(array_filter($after[1], static fn (string $w): bool => str_ends_with($w, 'wort')))];
        PHP));
    }

    // blueprint-test: S3-query.failed-vocabulary-write-is-repeated
    #[DataProvider('targets')]
    public function testAVocabularyWriteThatFailedOnceIsRepeated(string $target): void
    {
        self::assertSame(['failed' => true, 'equal' => true, 'words' => ['brauhaus']], self::search($target, <<<'PHP'
        boot();
        started();
        $pid = feed('companies_1');
        $listed('a', 'Zahnrad');
        $settled();
        failMongo(['update'], 1, ['closeConnection' => true, 'namespace' => getenv('MONGO_DB') . '.rm_companies_vocabulary']);
        $renamed('a', 'Brauhaus');
        $settled();
        stop($pid);
        failMongo([], 0, []);
        return ['failed' => str_contains(implode("\n", logged()), 'companies_1'), 'equal' => $equal(), 'words' => array_values(array_intersect($vocabulary(), ['zahnrad', 'brauhaus']))];
        PHP));
    }

    // blueprint-test: S3-query.narrowed-search-answers-like-a-scan
    #[DataProvider('targets')]
    public function testASearchAnswersLikeAScanAndReadsOnlyItsPageWhole(string $target): void
    {
        $data = Vectors::load('search')['data'];
        $requests = array_map(static function (array $s) use ($data): array {
            $query = explode('.', $s['case'])[0];
            $parts = $s['case'] === $query ? [] : preg_split('/\.(?=q=|districts=|branch=)/', substr($s['case'], strlen($query) + 1));

            return [$query, implode('&', array_filter([...$parts, $data['orders'][$query][$s['order']], $data['pages'][$query][$s['page']]]))];
        }, $data['sample']);
        $got = self::search($target, <<<'PHP'
        use App\Shared\Query\QueryEngine;
        use App\Shared\Query\QueryString;
        boot();
        foreach ($input['rows'] as $n => $row) {
            handOver('directory.company.listed', '/company/' . $row['id'], $row, $n + 1);
        }
        $engine = static fn (string $name): Closure => (new ReflectionMethod(QueryEngine::class, $name))->getClosure();
        [$queryWords, $scored, $ranked, $counted, $sortKeys] = array_map($engine, ['queryWords', 'scored', 'ranked', 'counted', 'sortKeys']);
        watchReads();
        $differ = [];
        $words = 0;
        foreach ($input['requests'] as [$query, $request]) {
            $tuned = str_ends_with($query, '-tuned');
            $spec = ('App\\Listing\\Query\\' . ($tuned ? 'FindCompaniesTuned' : 'FindCompanies') . 'Query')::SPEC;
            $all = array_map(static function (array $row) use ($tuned, $input, $spec): array {
                $own = $tuned ? array_intersect_key($row, array_flip($input['tunedFields'])) : $row;

                return $own + QueryEngine::reindex($own, [], $spec['search']);
            }, $input['rows']);
            $p = QueryEngine::parseParams($spec, QueryString::parse($request));
            $admits = static fn (?string $except): array => array_values(array_filter($all, static fn (array $r): bool => (!isset($p['districts']) || $except === 'district' || in_array($r['district'], $p['districts'], true))
                && (!isset($p['branch']) || $except === 'branchCodes' || in_array($p['branch'], $r['branchCodes'], true))));
            $stored = [];
            foreach ($all as $row) {
                array_push($stored, ...array_merge(...array_values($row['_words']), ...array_values($row['_second'])));
            }
            $blank = trim($p['q'] ?? '') === '';
            $asked = $blank ? null : $queryWords($spec['search'], $p['q'], array_values(array_unique($stored)), rows($tuned ? 'rm_companies_tuned' : 'rm_companies'));
            $score = static fn (array $of): array => $asked === [] ? [] : $scored($spec['search'], $of, $asked);
            $scan = $ranked($spec, $p, $score($admits(null)), $sortKeys($spec, $p), ($asked ?? []) !== []);
            foreach ($spec['facets'] as $facet) {
                $scan['facets'][$facet] = $counted($score($admits($facet)), $facet);
            }
            $scan['items'] = array_column($scan['items'], 'id');
            reads();
            ['status' => $status, 'body' => $body] = get('/listing/' . $query . '?' . $request);
            $whole = 0;
            foreach (reads() as $read) {
                foreach ($read['collection'] === 'rm_companies_vocabulary' ? [] : $read['docs'] as $doc) {
                    $found = is_array($doc) ? $doc['items'] ?? $doc['ranked'] ?? $doc : [];
                    // a page may come as one document or as one per row
                    foreach (array_is_list($found) ? $found : [$found] as $one) {
                        $whole += array_key_exists('description', $one) ? 1 : 0;
                    }
                }
            }
            $answer = ['items' => array_column($body['items'] ?? [], 'id')] + $body;
            if ($status !== 200 || $answer != json_decode(json_encode($scan), true) || $whole !== count($answer['items'])) {
                $differ[] = [$query, $request, $whole, $answer, $scan];
            }
            $words += isset($p['q']) ? 1 : 0;
        }
        return ['differ' => $differ, 'asked' => count($input['requests']), 'words' => $words > 20];
        PHP, ['rows' => $data['rows'], 'tunedFields' => $data['tunedFields'], 'requests' => $requests]);
        self::assertSame(['differ' => [], 'asked' => 44, 'words' => true], $got);
    }

    // blueprint-test: S3-query.distance-without-near-reads-nothing
    #[DataProvider('targets')]
    public function testASortByDistanceWithoutAPointIsRefusedBeforeAnyRead(string $target): void
    {
        self::assertSame([400, 'INVALID_PARAMETER', 'near', []], self::search($target, <<<'PHP'
        boot();
        started();
        get('/listing/find-companies?q=x');
        watchReads();
        $answer = get('/listing/find-companies?sort=distance');
        return [$answer['status'], $answer['body']['details']['errorCode'], $answer['body']['details']['parameter'], reads()];
        PHP));
    }

    // blueprint-test: S3-query.nearest-page-is-right-on-ties
    #[DataProvider('targets')]
    public function testRowsAtOneDistanceAreOnTheRightPage(string $target): void
    {
        $rows = array_map(static function (int $i): array {
            $tied = $i >= 10 && $i < 20;

            // the ids of the tied rows run against their distance below one meter
            return ['id' => $tied ? 't' . (29 - $i) : 'r' . ($i + 10), 'lat' => 51 + ($tied ? 0.01 + $i * 1e-8 : $i * 0.0008)];
        }, range(0, 29));
        $got = self::search($target, <<<'PHP'
        boot();
        foreach ($input as $n => $row) {
            $applyListed($n + 1, $row['id'], 'Firma', ['lat' => $row['lat'], 'lng' => 7]);
        }
        return array_map(static function (int $page) use ($search): array {
            $body = $search('sort=distance&near=51,7&page=' . $page);

            return [$body['total'], array_map(static fn (array $item, array $hit): array => [$item['id'], $hit['distance']], $body['items'], $body['hits'])];
        }, [1, 2]);
        PHP, $rows);
        $order = array_map(static fn (array $r): array => [$r['id'], (int) floor(2 * 6371000 * asin(sin(($r['lat'] - 51) * M_PI / 360)) + 0.5)], $rows);
        usort($order, static fn (array $a, array $b): int => $a[1] <=> $b[1] ?: strcmp($a[0], $b[0]));
        $tied = array_filter(array_count_values(array_column($order, 1)), static fn (int $n): bool => $n === 10);
        self::assertCount(1, $tied);
        self::assertLessThan(15, array_search(array_key_first($tied), array_column($order, 1), true));
        self::assertSame([[30, array_slice($order, 0, 15)], [30, array_slice($order, 15)]], $got);
    }

    private const CHANGED_PAGE = <<<'PHP'
    boot();
    $applyListed(1, 'a', 'Hammer Eins');
    $applyListed(2, 'b', 'Hammer Zwei');
    $applyListed(3, 'c', 'Hammer Zwölf');
    $change = null;
    // the page is read by the keys of its rows, after the scoring
    before('aggregate', 'rm_companies', static function (int $n, object $command) use (&$change): void {
        if ($change !== null && str_contains(json_encode($command), '"id":{"$in"')) {
            [$now, $change] = [$change, null];
            $now();
        }
    }, 0);
    $asked = static function (string $request, Closure $act) use (&$change, $search): array {
        $change = $act;
        $body = $search($request);

        return ['hooked' => $change === null, 'total' => $body['total'], 'items' => array_column($body['items'], 'id'), 'hits' => count($body['hits']), 'facets' => $body['facets'], 'hidden' => str_contains(json_encode($body), '"_')];
    };

    PHP;
    private const SCORED = ['district' => [['value' => 'ML', 'count' => 3]], 'branchCodes' => [['value' => '25', 'count' => 3]]];
    private const LEFT = ['hooked' => true, 'total' => 3, 'items' => ['a', 'c'], 'hits' => 2, 'facets' => self::SCORED, 'hidden' => false];

    // blueprint-test: R7-5.row-that-stops-matching-leaves-the-page
    #[DataProvider('targets')]
    public function testARowThatStopsMatchingLeavesThePageWithItsHit(string $target): void
    {
        $got = self::search($target, self::CHANGED_PAGE . <<<'PHP'
        // the third company matches in its city too, so a hit that moved by one shows
        $applyListed(4, 'c', 'Hammer Zwölf', ['city' => 'Hammer']);
        $answer = $asked('q=hammer&sort=name', fn () => $applyRenamed(5, 'b', 'Ziegelei'));
        $applyRenamed(6, 'b', 'Hammer Zwei');
        $change = fn () => $applyRenamed(7, 'b', 'Ziegelei');
        $body = $search('q=hammer&sort=name');
        return [$answer, array_map(static fn (array $item, array $hit): array => [$item['id'], $hit['matchedIn']], $body['items'], $body['hits'])];
        PHP);
        self::assertSame([self::LEFT, [['a', ['name']], ['c', ['name', 'city']]]], $got);
    }

    // blueprint-test: R7-5.row-that-left-the-filter-leaves-the-page
    #[DataProvider('targets')]
    public function testARowThatLeftTheFilterLeavesThePage(string $target): void
    {
        self::assertSame([self::LEFT, self::LEFT], self::search($target, self::CHANGED_PAGE . <<<'PHP'
        $word = $asked('q=hammer&sort=name&districts=ML', fn () => $applyListed(4, 'b', 'Hammer Zwei', ['district' => 'SP']));
        $applyListed(5, 'b', 'Hammer Zwei');
        return [$word, $asked('sort=distance&near=51,7&districts=ML', fn () => $applyListed(6, 'b', 'Hammer Zwei', ['district' => 'SP']))];
        PHP));
    }

    // blueprint-test: R7-5.removed-row-leaves-the-page
    #[DataProvider('targets')]
    public function testARemovedRowLeavesThePageAndAChangedOneStays(string $target): void
    {
        self::assertSame([true, 3, 2, [['a', 'Lohnfertigung'], ['c', 'Neu beschrieben']]], self::search($target, self::CHANGED_PAGE . <<<'PHP'
        $change = static function () use ($applyListed): void {
            rows('rm_companies')->deleteOne(['id' => 'b']);
            $applyListed(4, 'c', 'Hammer Zwölf', ['description' => 'Neu beschrieben']);
        };
        $body = $search('q=hammer&sort=name');
        return [$change === null, $body['total'], count($body['hits']), array_map(static fn (array $i): array => [$i['id'], $i['description']], $body['items'])];
        PHP));
    }

    // blueprint-test: R12-1.row-without-a-point-comes-last
    #[DataProvider('targets')]
    public function testARowWithoutAPointComesLast(string $target): void
    {
        $got = self::inApp($target, self::COMPANIES . <<<'PHP'
        boot();
        started();
        // a missing number read as 0 would make c4 the nearest row
        foreach ([['c3', 'Stahl D', 2], ['c1', 'Stahl C', 3], ['c2', 'Stahl B', 4], ['c4', 'Stahl E', 4], ['c5', 'Stahl A', 4]] as $i => [$id, $name, $lat]) {
            $applyListed($i + 1, $id, $name, ['lat' => $lat]);
        }
        rows('rm_companies')->updateOne(['id' => 'c2'], ['$unset' => ['lat' => '', 'lng' => '']]);
        rows('rm_companies')->updateOne(['id' => 'c4'], ['$set' => ['lat' => null]]);
        rows('rm_companies')->updateOne(['id' => 'c5'], ['$unset' => ['lng' => '']]);
        $ask = static function (string $request): array {
            ['status' => $status, 'body' => $body] = get('/listing/find-companies?near=0.5,7&' . $request);
            return [$status, $body['total'] ?? null, array_map(static fn (array $row, array $hit): array => [$row['id'], array_key_exists('distance', $hit) ? $hit['distance'] : 'none'], $body['items'] ?? [], $body['hits'] ?? [])];
        };
        $seen = [];
        foreach (['', '&q=stahl'] as $q) {
            foreach (['pageSize=50', 'pageSize=2&page=1', 'pageSize=2&page=2', 'pageSize=2&page=3'] as $part) {
                $seen[] = $ask('sort=distance&' . $part . $q);
            }
        }
        $seen[] = $ask('sort=name&pageSize=50');
        return $seen;
        PHP, example: '0009-search-index');
        [$c1, $c3, $c2, $c4, $c5] = [['c1', 277_987], ['c3', 166_792], ['c2', 'none'], ['c4', 'none'], ['c5', 'none']];
        $pages = [[200, 5, [$c3, $c1, $c2, $c4, $c5]], [200, 5, [$c3, $c1]], [200, 5, [$c2, $c4]], [200, 5, [$c5]]];
        self::assertSame([...$pages, ...$pages, [200, 5, [$c5, $c2, $c1, $c3, $c4]]], $got);
    }

    private static function search(string $target, string $body, mixed $input = null): mixed
    {
        return self::inApp($target, self::COMPANIES . $body, $input, '0009-search-index');
    }
}
