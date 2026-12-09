<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\ModelFactory;
use Esdm\Generator\Tests\Vectors\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the elements of a model mean in the app: lifecycles, rows, reactions, scenarios and FEEL in every place. */
final class ModelTest extends LiveTestCase
{
    // blueprint-test: R7-1.event-has-the-lifecycle-of-its-command
    public function testAnEventHasTheLifecycleOfItsCommand(): void
    {
        $plain = ['add-task' => 'create', 'rename-task' => 'mutate', 'delete-task' => 'delete', 'task-added' => 'create', 'task-renamed' => 'mutate', 'task-deleted' => 'delete'];
        self::assertSame($plain, self::lifecycles([]));
        self::assertSame(['task-renamed' => 'delete'] + $plain, ['task-renamed' => self::lifecycles(['lifecycle' => 'delete'])['task-renamed']] + self::lifecycles(['lifecycle' => 'delete']));
    }

    private const MORE_ROWS = <<<'YAML'
    ---
    apiVersion: schema.esdm.io/core/v1
    kind: event
    name: renamed
    scope: { domain: accounts, boundedContext: identity, aggregate: user }
    data:
      type: object
      properties: { id: { type: string }, name: { type: string } }
      required: [id, name]
    ---
    apiVersion: schema.esdm.io/core/v1
    kind: command
    name: rename-user
    scope: { domain: accounts, boundedContext: identity, aggregate: user }
    data:
      type: object
      properties: { id: { type: string }, name: { type: string } }
      required: [id, name]
    publishes: [renamed]
    ---
    apiVersion: schema.esdm.io/core/v1
    kind: read-model
    name: removals
    scope: { domain: accounts, boundedContext: identity }
    paradigm: tabular
    schema:
      type: object
      properties: { id: { type: string }, email: { type: string } }
      required: [id, email]
    projections:
      - { boundedContext: identity, aggregate: user, event: removed, rule: Insert a row with id and email. }
    ---
    apiVersion: schema.esdm.io/core/v1
    kind: read-model
    name: names
    scope: { domain: accounts, boundedContext: identity }
    paradigm: tabular
    schema:
      type: object
      properties: { id: { type: string }, name: { type: string } }
      required: [id, name]
    projections:
      - { boundedContext: identity, aggregate: user, event: renamed, rule: Keep the row. }
      - { boundedContext: identity, aggregate: user, event: registered, rule: Keep the row. }
    ---
    apiVersion: schema.esdm.io/core/v1
    kind: query
    name: list-users

    YAML;

    // blueprint-test: R7-1.rows-follow-anchor-and-delete
    #[DataProvider('targets')]
    public function testTheFirstCreateInsertsAndADeleteRemovesUnlessItIsTheAnchor(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        $ids = static fn (string $name, string $field = 'id'): array => array_column(iterator_to_array(rows($name)->find([], ['sort' => ['id' => 1]])), $field, 'id');
        $given = [
            ['registered', ['id' => 'u1', 'email' => 'a@x', 'name' => 'A', 'status' => 'active']],
            ['renamed', ['id' => 'u1', 'name' => 'B']],
            ['renamed', ['id' => 'u2', 'name' => 'C']],
            ['removed', ['id' => 'u1', 'email' => 'a@x', 'status' => 'removed']],
        ];
        $seen = [];
        foreach ($given as $n => [$name, $data]) {
            handOver('accounts.user.' . $name, '/user/' . $data['id'], $data, $n + 1);
            $seen[] = [$ids('rm_users'), $ids('rm_removals'), $ids('rm_names', 'name')];
        }
        return $seen;
        PHP, example: '0007-dynamic-consistency-boundary', edits: [[
            'file' => 'model/users.esdm.yaml',
            'from' => "---\napiVersion: schema.esdm.io/core/v1\nkind: query\nname: list-users\n",
            'to' => self::MORE_ROWS,
        ]]);
        self::assertSame([
            [['u1' => 'u1'], [], ['u1' => 'A']],
            [['u1' => 'u1'], [], ['u1' => 'B']],
            [['u1' => 'u1'], [], ['u1' => 'B']],
            [[], ['u1' => 'u1'], ['u1' => 'B']],
        ], $got);
    }

    // blueprint-test: R7-2.default-source-is-the-domain
    #[DataProvider('targets')]
    public function testTheSourceOfAnEventIsTheDomain(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        $status = post('/listing/list-company', $input)['status'];
        return [$status, Kit\raw()];
        PHP, ['id' => 'a', 'slug' => 'a', 'name' => 'A', 'city' => 'Olda', 'district' => 'ML', 'branchCodes' => ['25'], 'listedOn' => '2026-01-01'], example: '0008-query-parameters');
        self::assertSame([200, [['directory.company.listed', 'https://esdm-extensions.io/directory']]], [$got[0], array_map(static fn (array $e): array => [$e['type'], $e['source']], $got[1])]);
    }

    // blueprint-test: R7-3.clock-texts
    public function testTodayAndNowAreUtcTexts(): void
    {
        // 12:30 UTC is the next day there
        $got = App::once(App::files('library', App::ESDB), App::ESDB, <<<'PHP'
        eval('namespace App\Shared\Feel; function microtime(bool $float = false): string|float { return $GLOBALS["moment"]; }');
        date_default_timezone_set('Pacific/Auckland');
        $at = static function (string $moment): array {
            $GLOBALS['moment'] = $moment;

            return [App\Shared\Feel\Feel::today(), App\Shared\Feel\Feel::now()];
        };
        return [date('H', 1772337906), $at('0.07000000 1772337906'), $at('0.00000000 1772368200')];
        PHP, env: ['TZ' => 'Pacific/Auckland']);
        self::assertSame(['17', ['2026-03-01', '2026-03-01T04:05:06.070Z'], ['2026-03-01', '2026-03-01T12:30:00.000Z']], $got);
    }

    // blueprint-test: P0001.transition-events-set-the-state
    public function testEveryTransitionEventSetsTheState(): void
    {
        $got = App::once(App::files('library', App::ESDB), App::ESDB, <<<'PHP'
        $state = new App\Circulation\Domain\LoanState('l1');
        return array_map(static function (string $name) use ($state): string {
            $state->evolve('library.loan.' . $name, ['id' => 'l1']);

            return $state->status;
        }, ['loan-opened', 'loan-renewed', 'loan-overdue', 'loan-returned']);
        PHP);
        self::assertSame(['on-loan', 'on-loan', 'overdue', 'returned'], $got);
    }

    private const FEE_MAPPING = <<<'YAML'
    metadata:
      annotations:
        esdm-extensions.io/mapping: '{ id: readerId, reason: "unpaid fee" }'

    YAML;

    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function sameNames(): iterable
    {
        foreach (App::TARGETS as $target) {
            yield $target . ' without a mapping' => [$target, null];
            yield $target . ' with a mapping of the same names' => [$target, '{ id: id }'];
        }
    }

    // blueprint-test: P0005.default-mapping-changes-nothing
    #[DataProvider('sameNames')]
    public function testTheCommandTakesTheFieldsOfTheSameName(string $target, ?string $mapping): void
    {
        $required = "    reason: { type: string }\n  required: [id, reason]\npublishes:\n  - reader-blocked";
        $got = self::inApp($target, <<<'PHP'
        Kit\Sender::$goesOn = false;
        handOver('library.fine.fine-charged', '/fine/f1', ['id' => 'f1', 'loanId' => 'l1', 'readerId' => 'r1', 'amount' => 200, 'status' => 'open'], 1);
        return array_map(static fn (array $c): array => [$c['type'], $c['data']], sent());
        PHP, edits: [
            ['file' => 'model/members.esdm.yaml', 'from' => self::FEE_MAPPING, 'to' => $mapping === null ? '' : (string) preg_replace("/'.*'/", "'" . $mapping . "'", self::FEE_MAPPING)],
            ['file' => 'model/members.esdm.yaml', 'from' => $required, 'to' => str_replace("string }\n  required", "string, default: \"unpaid fee\" }\n  required", $required)],
        ]);
        self::assertSame([['library.reader.block-reader', ['id' => 'f1', 'reason' => 'unpaid fee']]], $got);
    }

    // blueprint-test: P0005.mapped-identity-is-the-target
    #[DataProvider('targets')]
    public function testAMappedIdentityIsTheTargetOfTheCommand(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        append('/reader/r1', 'library.reader.reader-registered', ['id' => 'r1', 'name' => 'R', 'email' => 'r@x']);
        append('/reader/r1', 'library.reader.card-issued', ['id' => 'r1', 'cardNumber' => 'c', 'validUntil' => '2027-01-01']);
        foreach (['f1', 'f2'] as $id) {
            append('/fine/' . $id, 'library.fine.fine-charged', ['id' => $id, 'loanId' => 'l', 'readerId' => 'r1', 'amount' => 1]);
        }
        $pid = feed('policy_block_on_fee_1');
        $last = (int) events('library.fine.fine-charged')[1]->id;
        until(static fn (): bool => (stored()->load('policy_block_on_fee_1') ?? 0) >= $last);
        stop($pid);
        return [array_map(static fn (array $c): string => $c['data']['id'], sent()), array_map(static fn (StoredEvent $e): array => [$e->subject, $e->payload['id'], $e->payload['reason']], events('library.reader.reader-blocked'))];
        PHP);
        self::assertSame([['r1', 'r1'], [['/reader/r1', 'r1', 'unpaid fee']]], $got);
    }

    // blueprint-test: P0005.omitted-field-is-not-filled-by-name
    #[DataProvider('targets')]
    public function testAFieldTheMappingOmitsIsNotFilledByItsName(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        append('/title/t1', 'library.title.title-cataloged', ['id' => 't1', 'title' => 'T', 'authors' => 'A', 'isbn' => '978-1', 'year' => 2020, 'subjects' => ['S'], 'genre' => 'g', 'branch' => 'b', 'lat' => 1, 'lng' => 2, 'inventoryNumber' => 'n', 'shelfMark' => 's']);
        $source = events()[0]->id;
        $pid = feed('policy_stock_first_copy_1');
        until(static fn (): bool => (stored()->load('policy_stock_first_copy_1') ?? -1) >= (int) $source);
        stop($pid);
        $minted = App\Shared\Subscription\Causation::mintedId('policy_stock_first_copy_1:' . $source . ':0');
        return array_map(static fn (StoredEvent $e): array => [$e->payload['titleId'], $e->payload['id'] === $minted, $e->subject === '/copy/' . $minted, array_key_exists('isbn', $e->payload)], events('library.copy.copy-added'));
        PHP, edits: [
            ['file' => 'model/circulation.esdm.yaml', 'from' => self::COPY_ADDED, 'to' => self::COPY_ADDED . "    isbn: { type: string }\n"],
            ['file' => 'model/circulation.esdm.yaml', 'from' => self::ADD_COPY, 'to' => str_replace("properties:\n", "properties:\n    id: { type: string }\n    isbn: { type: string }\n", self::ADD_COPY)],
        ]);
        self::assertSame([['t1', true, true, false]], $got);
    }

    private const COPY_ADDED = "name: copy-added\nscope:\n  domain: library\n  boundedContext: circulation\n  aggregate: copy\ndata:\n  type: object\n  properties:\n";
    private const ADD_COPY = "  properties:\n    titleId: { type: string }\n    title: { type: string }\n";

    // blueprint-test: P1001-2.row-key-is-the-declared-field
    #[DataProvider('targets')]
    public function testTheKeyOfARowIsTheDeclaredField(string $target): void
    {
        $number = ['invoiceNumber' => Models::TEXT];
        $got = self::inApp($target, <<<'PHP'
        boot();
        $numbers = static fn (): array => array_column(iterator_to_array(rows('rm_invoices')->find()), 'invoiceNumber');
        handOver('lab.invoice.invoice-raised', '/invoice/i1', ['id' => 'i1', 'invoiceNumber' => 'R-7'], 1);
        $first = $numbers();
        handOver('lab.invoice.invoice-printed', '/invoice/i1', ['id' => 'i1'], 2);
        return [$first, $numbers(), wired()['invoices_1']->types];
        PHP, model: Models::of(
            Models::aggregate('invoice', $number),
            Models::event('invoice', 'invoice-raised', $number),
            Models::event('invoice', 'invoice-printed'),
            Models::command('invoice', 'raise-invoice', 'invoice-raised', $number),
            Models::command('invoice', 'print-invoice', 'invoice-printed'),
            Models::readModel('invoices', $number, [['invoice', 'invoice-raised']]),
        ));
        self::assertSame([['R-7'], ['R-7'], ['lab.invoice.invoice-raised']], $got);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function withScenarios(): iterable
    {
        foreach (App::TARGETS as $target) {
            foreach (['orders', 'todo'] as $example) {
                yield $target . ' ' . $example => [$target, $example];
            }
        }
    }

    // blueprint-test: P1001-5.model-scenarios-hold
    #[DataProvider('withScenarios')]
    public function testEveryScenarioHolds(string $target, string $example): void
    {
        $scenarios = [];
        foreach ((new DocumentLoader())->loadDirectory(__DIR__ . '/../../examples/' . $example . '/model') as $document) {
            foreach (($document['kind'] ?? null) === 'feature' ? $document['scenarios'] : [] as $scenario) {
                $scenarios[] = $scenario['name'];
            }
        }
        self::assertNotSame([], $scenarios);
        $app = App::write(App::files($example, $target), $target);
        try {
            [$code, $output] = $app->run(['php', dirname(__DIR__, 2) . '/vendor/bin/phpunit', '--testdox', '--colors=never', '-c', $app->dir . '/phpunit.xml.dist', '--bootstrap', $app->dir . '/vendor/autoload.php']);
        } finally {
            $app->delete();
        }
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('OK (' . count($scenarios) . ' test', $output);
    }

    // blueprint-test: P1002-7.policy-without-read-models-has-a-cursor
    #[DataProvider('targets')]
    public function testAPolicyHasACursorInAModelWithoutAReadModel(string $target): void
    {
        $id = 'policy_note_on_task_1';
        self::withApp($target, static function (App $app) use ($id): void {
            $got = $app->ask(self::KIT . <<<'PHP'
            boot();
            append('/task/t0', 'lab.task.task-added', ['id' => 't0']);
            started();
            $before = stored()->load($input);
            $head = store()->head();
            $pid = feed($input);
            append('/task/t1', 'lab.task.task-added', ['id' => 't1']);
            until(static fn (): bool => events('lab.note.note-written') !== []);
            until(static fn (): bool => stored()->load($input) > $head);
            stop($pid);
            return [$before === $head, array_map(static fn (StoredEvent $e): string => explode(':', $e->causationId)[0], events('lab.note.note-written'))];
            PHP, $id);
            self::assertSame([true, [$id]], $got);
            self::assertSame([$id], array_column($app->ops('status')['answer']['subscriptions'], 'id'));
        }, model: Models::of(
            Models::aggregate('task'),
            Models::event('task', 'task-added'),
            Models::command('task', 'add-task', 'task-added'),
            Models::aggregate('note'),
            Models::event('note', 'note-written'),
            Models::command('note', 'create-note', 'note-written'),
            Models::policy('note-on-task', Models::at('task', ['event' => 'task-added']), Models::at('note', ['command' => 'create-note']), ['mapping' => '{ id: id }']),
        ));
    }

    private const OPEN_ENDS = [
        'null-plus', 'count-of-null', 'null-not-equals-number', 'null-equals-null-field', 'text-not-equal-number', 'false-before-true', 'date-time-plus-days', 'date-stays-a-date', 'sum-of-three-tenths',
    ];

    // blueprint-test: R7-15.open-ends-hold-in-every-path
    public function testTheOpenEndsOfFeelAreTheSameInEveryPlace(): void
    {
        $cases = self::openEnds();
        $of = static fn (string $how, string $root): array => array_map(static fn (array $c): string => $c[$how]($root), $cases);
        $places = [
            'guard' => $of('asked', ''),
            'mapping' => $of('under', ''),
            // the fields of the one event stand in the condition of a filter
            'invariant' => array_map(static fn (string $rule): string => "count(events[$rule]) = 1", $of('asked', 'data.')),
            'rule' => $of('under', 'event.'),
            'end' => $of('asked', 'state.'),
        ];
        $got = App::once(App::ofModel(self::feelModel($places), App::ESDB), App::ESDB, <<<'PHP'
        use App\Shared\Boundary\Boundaries;
        use App\Shared\EventStore\DomainEvent;
        use App\Shared\Process\Core;
        use App\Work\Domain\Probe;
        use App\Work\Domain\ProbeState;
        $data = ['id' => 'p1'] + $input['data'];
        $all = range(0, $input['count'] - 1);
        $state = new ProbeState('p1');
        $state->evolve('lab.probe.probe-added', $data + ['status' => 'open']);
        $guard = array_map(static function (int $n) use ($state): bool {
            try {
                Probe::{'decideCheckProbe' . $n}($state, new ('App\\Work\\Domain\\Command\\CheckProbe' . $n)(['id' => 'p1']));

                return true;
            } catch (App\Shared\GuardViolation) {
                return false;
            }
        }, $all);
        $policy = new ReflectionMethod('App\\Work\\Policy\\CopyProbePolicy', 'commands');
        $mapped = $policy->invoke(null, Kit\storeEvent('lab.probe.probe-added', '/probe/p1', $data, 1))[0][1];
        $invariant = array_map(static fn (int $n): bool => Boundaries::check(Boundaries::plan(['App\\Work\\Boundary\\Limit' . $n . 'Boundary'], [new App\Shared\EventStore\DomainEvent('lab.probe.probe-added', $data)])[0], [Kit\storeEvent('lab.probe.probe-added', '/probe/p1', $data, 1)], []) === null, $all);
        $step = static function (string $name) use ($data): array {
            $def = new ('App\\Process\\' . $name . 'Process')();

            return Core::onEvent($def, null, ['id' => '1', 'position' => 1, 'type' => 'lab.probe.probe-added', 'time' => '2026-01-01T00:00:00.000Z', 'data' => $data], static fn (): string => 'a')['doc'];
        };
        $values = $step('Values')['state'];
        $value = static fn (array $from): array => array_map(static fn (int $n): mixed => $from['v' . $n] ?? null, $all);

        return ['guard' => $guard, 'mapping' => $value($mapped), 'invariant' => $invariant, 'rule' => $value($values), 'end' => array_map(static fn (int $n): bool => $step('End' . $n)['retired'], $all)];
        PHP, ['count' => count($cases), 'data' => array_merge(...array_column($cases, 'data'))]);

        foreach ($cases as $n => $case) {
            $holds = is_bool($case['value']) ? $case['value'] : true;
            foreach (['guard', 'invariant', 'end'] as $place) {
                self::assertSame($holds, $got[$place][$n], $case['id'] . ' in ' . $place);
            }
            foreach (['mapping', 'rule'] as $place) {
                // where an order or comparison gives null, the value is null
                self::assertEquals($case['value'], is_bool($case['value']) ? $got[$place][$n] ?? false : $got[$place][$n], $case['id'] . ' in ' . $place);
            }
        }
    }

    // blueprint-test: R7-15.open-ends-hold-in-every-path
    public function testNotInCapitalLettersIsRefusedInEveryPlace(): void
    {
        $case = self::openEnds()[array_search('false-before-true', self::OPEN_ENDS, true)];
        $flag = (string) array_key_first($case['data']);
        $places = static fn (string $not): array => [
            ['guard' => [$not . '(' . $flag . ')']],
            ['mapping' => [$not . '(' . $flag . ')']],
            ['invariant' => [$not . '(count(events) = 2)']],
            ['rule' => [$not . '(event.' . $flag . ')']],
            ['end' => [$not . '(state.' . $flag . ')']],
        ];
        $dir = sys_get_temp_dir() . '/esdm-not-' . bin2hex(random_bytes(6));
        mkdir($dir . '/model', 0777, true);
        try {
            foreach (['symfony-patchlevel-postgres', 'symfony-eventsourcingdb'] as $target) {
                foreach (['not' => 0, 'NOT' => 1] as $not => $expected) {
                    foreach ($places($not) as $place) {
                        exec('rm -rf ' . escapeshellarg($dir . '/out'));
                        file_put_contents($dir . '/model/model.esdm.yaml', self::feelModel($place));
                        $said = [];
                        exec(sprintf('php %s generate %s --skip-lint --target %s --model %s --out %s 2>&1', escapeshellarg(dirname(__DIR__, 2) . '/bin/esdmgen'), escapeshellarg($dir), $target, escapeshellarg($dir . '/model'), escapeshellarg($dir . '/out')), $said, $code);
                        self::assertSame([$expected, $expected === 0], [$code, is_dir($dir . '/out')], json_encode($place) . implode("\n", $said));
                        if ($expected === 1) {
                            self::assertMatchesRegularExpression('/Expected (eof|"}"),\s+got "\\("/', implode("\n", $said));
                        }
                    }
                }
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    // blueprint-test: R8-9.absent-optional-field-is-not-stated
    #[DataProvider('targets')]
    public function testAnAbsentOptionalFieldChangesNothingAndANullClears(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        $state = new App\Work\Domain\ItemState('i1');
        $seen = [];
        foreach ([['added', []], ['changed', ['note' => 'a', 'size' => 3, 'extra' => 'x']], ['changed', []], ['changed', ['extra' => null]]] as $n => [$name, $data]) {
            Kit\Sender::$goesOn = false;
            handOver('lab.item.item-' . $name, '/item/i1', ['id' => 'i1'] + $data, $n + 1);
            $state->evolve('lab.item.item-' . $name, ['id' => 'i1'] + $data);
            $row = rows('rm_items')->findOne(['id' => 'i1']);
            $seen[] = [[$row['note'], $row['size'], $row['extra']], [$state->note, $state->size, $state->extra]];
        }
        return $seen;
        PHP, model: self::items());
        self::assertSame(array_map(static fn (array $v): array => [$v, $v], [[null, 7, null], ['a', 3, 'x'], ['a', 3, 'x'], ['a', 3, null]]), $got);
    }

    // blueprint-test: R8-9.absent-optional-field-is-not-stated
    #[DataProvider('targets')]
    public function testACommandWithoutAnOptionalFieldStoresAnEventWithoutIt(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        $codes = [post('/work/add-item', ['id' => 'i1'])['status'], post('/work/change-item', ['id' => 'i1', 'extra' => null])['status']];
        return [$codes, array_map(static fn (StoredEvent $e): array => $e->payload, events())];
        PHP, model: self::items());
        self::assertSame([200, 200], $got[0]);
        self::assertSame(['id' => 'i1'], array_diff_key($got[1][0], ['size' => 7]));
        self::assertArrayNotHasKey('note', $got[1][1]);
        self::assertNull($got[1][1]['extra']);
        self::assertArrayHasKey('extra', $got[1][1]);
    }

    // blueprint-test: R8-9.mapped-null-leaves-an-optional-field-out
    #[DataProvider('targets')]
    public function testAMappingThatGivesNullLeavesAnOptionalFieldOut(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        Kit\Sender::$goesOn = false;
        handOver('lab.item.item-added', '/item/i1', ['id' => 'i1', 'extra' => null], 1);
        $step = App\Shared\Process\Core::onEvent(new App\Process\CopiesProcess(), null, ['id' => '1', 'position' => 1, 'type' => 'lab.item.item-added', 'time' => '2026-01-01T00:00:00.000Z', 'data' => ['id' => 'i1', 'extra' => null]], static fn (): string => 'a');
        return [sent()[0]['data'], $step['commands'][0]['data']];
        PHP, model: self::items());
        self::assertSame([['id' => 'i1', 'extra' => null], ['id' => 'i1', 'extra' => null]], $got);
    }

    private static function items(): string
    {
        $optional = ['note' => Models::TEXT, 'size' => ['type' => 'integer', 'default' => 7], 'extra' => []];
        $copied = ['note' => Models::TEXT, 'extra' => []];
        $added = Models::at('item', ['event' => 'item-added']);
        $add = Models::at('copy', ['command' => 'add-copy']);

        return Models::of(
            Models::aggregate('item', $optional),
            Models::event('item', 'item-added', $optional),
            Models::command('item', 'add-item', 'item-added', $optional),
            Models::event('item', 'item-changed', $optional),
            Models::command('item', 'change-item', 'item-changed', $copied),
            Models::aggregate('copy', $copied),
            Models::event('copy', 'copy-added', $copied),
            Models::command('copy', 'add-copy', 'copy-added', $copied),
            Models::policy('copy-item', $added, $add, ['mapping' => '{ id: id, note: note, extra: extra }']),
            Models::manager('copies', ['note' => Models::TEXT], $added, '{ set: { note: event.note }, emit: { "add-copy": { id: event.id, note: state.note, extra: state.note } } }', 'state.note = "over"', [$add]),
            Models::readModel('items', ['id' => Models::TEXT] + $optional, [['item', 'item-added'], ['item', 'item-changed']], ['id']),
        );
    }

    /** @param array<string, string> $renamed annotations @return array<string, string> */
    private static function lifecycles(array $renamed): array
    {
        $title = ['title' => Models::TEXT];
        $dir = sys_get_temp_dir() . '/esdm-model-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            file_put_contents($dir . '/model.esdm.yaml', Models::of(
                Models::aggregate('task', $title),
                Models::event('task', 'task-added', $title),
                Models::event('task', 'task-renamed', $title, $renamed),
                Models::event('task', 'task-deleted'),
                Models::command('task', 'add-task', 'task-added', $title),
                Models::command('task', 'rename-task', 'task-renamed', $title),
                Models::command('task', 'delete-task', 'task-deleted'),
            ));
            $task = (new ModelFactory())->create((new DocumentLoader())->loadDirectory($dir))->boundedContexts[0]->aggregates[0];
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $found = [];
        foreach ([...$task->commands, ...$task->events] as $element) {
            $found[$element->name] = $element->lifecycle->value;
        }

        return $found;
    }

    /** @return list<array{id: string, value: mixed, types: array<string, mixed>, data: array<string, mixed>, under: \Closure(string): string, asked: \Closure(string): string}> */
    private static function openEnds(): array
    {
        $cases = array_column(Vectors::load('feel')['cases'], null, 'id');

        return array_map(static function (string $id, int $n) use ($cases): array {
            $input = $cases[$id]['input'];
            $value = $cases[$id]['expect']['value'];
            $named = static fn (array $of): array => array_combine(array_map(static fn (string $name): string => 'f' . $n . $name, array_keys($of)), array_values($of));
            // the expression with its names under a root (`event.`) or bare
            $under = static fn (string $root): string => (string) preg_replace_callback(
                '/"[^"]*"|\b[a-z]+\b/',
                static fn (array $word): string => array_key_exists($word[0], $input['fields']) ? $root . 'f' . $n . $word[0] : $word[0],
                $input['expression'],
            );

            return [
                'id' => $id,
                'value' => $value,
                'types' => $named(array_map(static fn (string $type): array => $type === 'any' ? [] : ['type' => $type], $input['fields'])),
                'data' => $named($input['context']),
                'under' => $under,
                // true where the case holds: the place can only answer true or false
                'asked' => static fn (string $root): string => is_bool($value) ? $under($root) : '(' . $under($root) . ') = ' . json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
            ];
        }, self::OPEN_ENDS, array_keys(self::OPEN_ENDS));
    }

    /** @param array<string, list<string>> $places the expressions per place of the model */
    private static function feelModel(array $places): string
    {
        $places += ['guard' => [], 'mapping' => [], 'invariant' => [], 'rule' => [], 'end' => []];
        $fields = array_merge(...array_column(self::openEnds(), 'types'));
        $values = static fn (array $of): array => array_fill_keys(array_map(static fn (int $n): string => 'v' . $n, array_keys($of)), []);
        $added = Models::at('probe', ['event' => 'probe-added']);
        $manager = static fn (string $name, array $set, string $ends): array => Models::manager($name, ['done' => Models::TEXT + ['default' => '']] + $fields + $values($places['rule']), $added, '{ set: { ' . implode(', ', $set) . ' } }', $ends);
        $numbered = static fn (array $of): array => array_map(static fn (string $e, int $n): string => 'v' . $n . ': ' . $e, $of, array_keys($of));
        $documents = [Models::aggregate('probe', $fields), Models::event('probe', 'probe-added', $fields), Models::command('probe', 'add-probe', 'probe-added', $fields)];
        foreach (array_keys($places['guard']) as $n) {
            array_push($documents, Models::event('probe', 'probe-checked' . $n), Models::command('probe', 'check-probe' . $n, 'probe-checked' . $n));
        }
        if ($places['guard'] !== []) {
            $documents[] = [
                'apiVersion' => 'schema.esdm.io/state-machine/v1', 'kind' => 'state-machine', 'name' => 'probe-lifecycle',
                'scope' => ['domain' => 'lab', 'boundedContext' => 'work', 'aggregate' => 'probe'],
                'initial' => 'open', 'states' => [['name' => 'open']],
                'transitions' => [['on' => 'probe-added', 'to' => 'open']],
                'admits' => array_map(static fn (string $when, int $n): array => ['command' => 'check-probe' . $n, 'from' => ['open'], 'when' => $when], $places['guard'], array_keys($places['guard'])),
            ];
        }
        if ($places['mapping'] !== []) {
            $copied = $values($places['mapping']);
            array_push(
                $documents,
                Models::aggregate('copy', $copied),
                Models::event('copy', 'copy-added', $copied),
                Models::command('copy', 'add-copy', 'copy-added', $copied),
                Models::policy('copy-probe', $added, Models::at('copy', ['command' => 'add-copy']), ['mapping' => '{ ' . implode(', ', ['id: id', ...$numbered($places['mapping'])]) . ' }']),
            );
        }
        foreach ($places['invariant'] as $n => $rule) {
            $documents[] = [
                'apiVersion' => 'schema.esdm.io/core/v1', 'kind' => 'dynamic-consistency-boundary', 'name' => 'limit' . $n,
                'metadata' => ['annotations' => ['esdm-extensions.io/lang' => 'feel']],
                'scope' => ['domain' => 'lab', 'boundedContext' => 'work'],
                'identifiedBy' => [['name' => 'probe', 'source' => 'command-payload', 'field' => 'id']],
                'consults' => [Models::at('probe', ['event' => 'probe-added', 'criteria' => 'event.id = probe'])],
                'invariants' => [['name' => 'holds' . $n, 'rule' => $rule]],
            ];
        }
        if ($places['rule'] !== []) {
            $documents[] = $manager('values', $numbered($places['rule']), 'state.done = "over"');
        }
        foreach ($places['end'] as $n => $condition) {
            $documents[] = $manager('end' . $n, array_map(static fn (string $f): string => $f . ': event.' . $f, array_keys($fields)), $condition);
        }

        return Models::of(...[...$documents, Models::readModel('probes', ['id' => Models::TEXT], [['probe', 'probe-added']])]);
    }
}
