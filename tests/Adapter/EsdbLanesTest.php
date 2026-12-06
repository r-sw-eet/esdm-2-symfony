<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\EventStream;
use App\Shared\Subscription\Fanout;
use App\Shared\Subscription\Cursors;
use App\Shared\Subscription\FailureRule;
use App\Shared\Subscription\TransientFailure;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;
use Thenativeweb\Eventsourcingdb\Client;

/**
 * symfony-eventsourcingdb: a lane that fell behind catches up in passes. It takes every event that
 * has arrived off the stream, and a pass of reactions is one write to the event store and one cursor
 * move, where one of each per event bounds the lane at one store round trip per reaction.
 */
final class EsdbLanesTest extends TestCase
{
    private const NS = 'EsdbLanesTest';

    /** @var resource|null */
    private static $server = null;
    private static string $serverUrl = '';
    private static string $router = '';

    public static function setUpBeforeClass(): void
    {
        EsdbStandIn::define();
        if (!class_exists('Symfony\\Component\\Uid\\Uuid')) {
            eval('namespace Symfony\\Component\\Uid; final class Uuid { public static function v7(): self { return new self(); } public function toRfc4122(): string { return bin2hex(random_bytes(8)); } }');
        }
        $files = Fixtures::files('library', 'esdb');
        foreach ([
            'src/Shared/DomainViolation.php', 'src/Shared/IllegalTransition.php', 'src/Shared/ConcurrencyViolation.php', 'src/Shared/MalformedSubject.php', 'src/Shared/SubjectNotPristine.php', 'src/Shared/Errors.php',
            'src/Shared/EventStore/DomainEvent.php', 'src/Shared/EventStore/EventTypes.php', 'src/Shared/EventStore/SchemaMismatch.php', 'src/Shared/EventStore/EventSchema.php', 'src/Shared/EventStore/StoredEvent.php', 'src/Shared/EventStore/EventConsumer.php', 'src/Shared/EventStore/UndecodableEvent.php', 'src/Shared/EventStore/BoundaryCondition.php', 'src/Shared/EventStore/StoreConnection.php', 'src/Shared/Subscription/TransientFailure.php', 'src/Shared/Subscription/Failure.php', 'src/Shared/EventStore/EventStore.php',
            'src/Cataloging/Domain/Event/TitleEvents.php', 'src/Circulation/Domain/Event/CopyEvents.php', 'src/Circulation/Domain/CopyState.php', 'src/Circulation/Domain/Copy.php',
            'src/Circulation/Domain/Command/AddCopy.php', 'src/Circulation/Application/CopyService.php', 'src/Circulation/Policy/StockFirstCopyPolicy.php',
            'src/Fines/Domain/Event/FineEvents.php', 'src/Members/Domain/Event/ReaderEvents.php', 'src/Members/Domain/ReaderState.php', 'src/Members/Domain/Reader.php',
            'src/Members/Domain/Command/BlockReader.php', 'src/Members/Application/ReaderService.php', 'src/Members/Policy/BlockOnFeePolicy.php',
            'src/Circulation/Domain/Event/LoanEvents.php', 'src/Circulation/Domain/LoanState.php', 'src/Circulation/Domain/Loan.php', 'src/Circulation/Domain/Command/OpenLoan.php',
            'src/Circulation/Domain/Command/RenewLoan.php', 'src/Circulation/Boundary/AtMostTwoRenewalsBoundary.php', 'src/Shared/InvariantViolation.php', 'src/Shared/Boundary/Boundaries.php', 'src/Shared/EventStore/Write.php', 'src/Circulation/Application/LoanService.php', 'src/Circulation/Policy/OpenLoanOnCheckOutPolicy.php',
        ] as $path) {
            EsdbStandIn::load($files, self::NS, $path);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$router !== '') {
            @unlink(self::$router);
        }
    }

    /** @var list<string> what the fan-out logged */
    private array $log = [];

    protected function setUp(): void
    {
        Client::reset();
        $this->log = [];
        $this->cursors = new HookedCursors();
    }

    /** A fan-out whose log lines the test can read. */
    private function fanout(?FailureRule $rule = null): Fanout
    {
        $log = function (string $level, string $line): void {
            $this->log[] = $level . ' ' . $line;
        };

        return new Fanout($rule ?? new FailureRule(null, $log, null, static function (): void {
        }), $this->cursors, $log);
    }

    private HookedCursors $cursors;

    /** A subscription at a cursor; every durable cursor move goes to $advance. */
    private function add(Fanout $fanout, string $id, string $root, int $cursor, \Closure $handle, ?\Closure $advance = null): void
    {
        $this->cursors->seed($id, $cursor, $advance);
        $fanout->add($id, $root, null, static fn (mixed $event): mixed => $event, $handle);
    }

    private static function store(): object
    {
        $class = self::NS . '\\Shared\\EventStore\\EventStore';

        $connection = self::NS . '\\Shared\\EventStore\\StoreConnection';

        return new $class(new $connection('http://store', 'token'), 'https://test');
    }

    private static function domainEvent(string $type, array $data): object
    {
        $class = self::NS . '\\Shared\\EventStore\\DomainEvent';

        return new $class($type, $data);
    }

    /** @return array{0: int, 1: string, 2: string, 3: object} a stream entry as the observe worker builds it */
    private static function entry(int $id, string $subject, string $type, array $payload): array
    {
        $class = self::NS . '\\Shared\\EventStore\\StoredEvent';

        return [$id, $subject, $type, new $class((string) $id, $subject, $type, $payload, 'corr-' . $id, new \DateTimeImmutable('2026-01-01T00:00:00Z'))];
    }

    private static function type(string $class, string $name): string
    {
        return constant(self::NS . '\\' . $class . '::' . $name);
    }

    /** @return list<string> the types in the stand-in store, in order */
    private static function stored(string $type): array
    {
        return array_values(array_filter(array_map(static fn (object $e): string => $e->type, Client::$events), static fn (string $t): bool => $t === $type));
    }

    // ---- the fan-out: a burst is one pass --------------------------------------------------

    /** @param list<int> $ids */
    private static function burst(array $ids, string $root = '/t'): array
    {
        return array_map(static fn (int $id): array => [$id, $root . '/' . $id, 'app.t.made', $id], $ids);
    }

    /** Catches a lane that holds a burst's reactions back as one write, or moves its durable cursor once per event. */
    public function testEachReactionOfABurstIsAWriteOfItsOwnAndTheCursorMovesOnce(): void
    {
        $writes = new StoreWrites();
        $moves = [];
        $fanout = $this->fanout();
        $this->add($fanout, 'stock', '/t', -1, static fn (int $event) => $writes->write('r' . $event), static function (int $at) use (&$moves): void {
            $moves[] = $at;
        });

        $fanout->deliverAll(self::burst(range(1, 50)));

        self::assertSame(50, $writes->requests, 'one send per reaction');
        self::assertSame(array_map(static fn (int $i): string => 'r' . $i, range(1, 50)), $writes->stored, 'in stream order');
        self::assertSame([50], $moves, 'and the cursor moves once, behind the last');
        self::assertSame(50, $fanout->cursor('stock'));
    }

    /** Catches a pass that swallows an event's failure, skips the event, or tries it more than three times. */
    public function testAFailingEventInABurstHaltsOnItAfterThreeAttempts(): void
    {
        $writes = new StoreWrites();
        $seen = [];
        $guard = new FailureRule(null, static function (): void {
        }, null, static function (): void {
        });
        $fanout = $this->fanout($guard);
        $this->add($fanout, 'stock', '/t', -1, static function (int $event) use ($writes, &$seen): void {
            $seen[] = $event;
            if ($event === 3) {
                throw new \LogicException('no such column');
            }
            $writes->write('r' . $event);
        });

        $fanout->deliverAll(self::burst([1, 2, 3, 4, 5]));

        self::assertSame([1, 2, 3, 3, 3], $seen, 'three attempts; nothing after the event runs');
        self::assertSame(['r1', 'r2'], $writes->stored, 'the reactions before it are in');
        self::assertTrue($guard->isHalted('stock'));
        self::assertSame(2, $fanout->cursor('stock'), 'the cursor stays before the event');
        self::assertSame(3, $guard->statuses()[0]['attempts']);
    }

    /** Catches a subscription that handles events before its cursor or outside its own subjects. */
    public function testASubscriptionHandlesOnlyItsOwnSubjectsAfterItsCursor(): void
    {
        $seen = [];
        $fanout = $this->fanout();
        $this->add($fanout, 'rows_1', '/t', 2, static function (int $event) use (&$seen): void {
            $seen[] = $event;
        });
        $this->add($fanout, 'other_1', '/u', -1, static function (int $event) use (&$seen): void {
            $seen[] = -$event;
        });

        $fanout->deliverAll(self::burst([1, 2, 3, 4]));

        self::assertSame([3, 4], $seen, 'after its cursor, its own subjects only');
        self::assertSame(4, $fanout->cursor('rows_1'));
        self::assertSame(-1, $fanout->cursor('other_1'));
    }

    // ---- the emitted event store: one policy command per send ---------------------------

    /** Catches a policy lane on the emitted store that holds a burst's reactions back as one write. */
    public function testEachPolicyReactionOnTheEmittedStoreIsOneWriteRequest(): void
    {
        $store = self::store();
        $service = self::NS . '\\Circulation\\Application\\CopyService';
        $policy = self::NS . '\\Circulation\\Policy\\StockFirstCopyPolicy';
        $policy = new $policy(new $service($store));
        $fanout = $this->fanout();
        $moves = [];
        $this->add($fanout, 'stock_first_copy', '/title', -1, $policy->onStockFirstCopy(...), static function (int $at) use (&$moves): void {
            $moves[] = $at;
        });

        $burst = [];
        for ($i = 0; $i < 30; $i++) {
            $burst[] = self::entry($i, '/title/t' . $i, self::type('Cataloging\\Domain\\Event\\TitleEvents', 'TITLE_CATALOGED'), ['id' => 't' . $i, 'title' => 'Momo ' . $i, 'inventoryNumber' => 'I-' . $i]);
        }
        $fanout->deliverAll($burst);

        self::assertCount(30, self::stored(self::type('Circulation\\Domain\\Event\\CopyEvents', 'COPY_ADDED')), 'every title got its first copy');
        self::assertSame(30, Client::$writes, 'each in a request of its own');
        self::assertSame([29], $moves);
    }

    /** Catches a command the store refuses (schema conflict) sent more or less than three times when it arrives in a burst. */
    public function testACommandTheStoreRefusesInABurstIsSentExactlyThreeTimes(): void
    {
        $store = self::store();
        $service = self::NS . '\\Circulation\\Application\\CopyService';
        $policy = self::NS . '\\Circulation\\Policy\\StockFirstCopyPolicy';
        $policy = new $policy(new $service($store));
        $rule = new FailureRule(null, static function (): void {
        }, null, static function (): void {
        });
        $fanout = $this->fanout($rule);
        $this->add($fanout, 'stock_first_copy', '/title', -1, $policy->onStockFirstCopy(...));
        $sends = 0;
        Client::$refuse = static function (array $events) use (&$sends): void {
            foreach ($events as $event) {
                if (str_contains(json_encode($event->data, JSON_THROW_ON_ERROR), '"I-2"')) {
                    $sends++;

                    throw new \RuntimeException('Failed to write events, schema conflict: event does not match its schema', 409);
                }
            }
        };

        $burst = [];
        for ($i = 0; $i < 5; $i++) {
            $burst[] = self::entry($i, '/title/t' . $i, self::type('Cataloging\\Domain\\Event\\TitleEvents', 'TITLE_CATALOGED'), ['id' => 't' . $i, 'title' => 'Momo ' . $i, 'inventoryNumber' => 'I-' . $i]);
        }
        $fanout->deliverAll($burst);

        self::assertSame(3, $sends, 'exactly three sends of the refused command');
        self::assertTrue($rule->isHalted('stock_first_copy'));
        self::assertSame(1, $fanout->cursor('stock_first_copy'), 'the cursor stays before it');
        self::assertCount(2, self::stored(self::type('Circulation\\Domain\\Event\\CopyEvents', 'COPY_ADDED')), 'the reactions before it are in');
    }

    /** Catches two decisions on one subject sharing a write: the second decided on a state the first had changed. */
    public function testAReactionOnASubjectThePassAlreadyWroteDecidesOnItsEvent(): void
    {
        $store = self::store();
        $reader = '/reader/r1';
        $store->append($reader, [self::domainEvent(self::type('Members\\Domain\\Event\\ReaderEvents', 'READER_REGISTERED'), ['id' => 'r1', 'name' => 'Ada', 'email' => 'ada@example.org'])], 'seed', 'pristine');
        $store->append($reader, [self::domainEvent(self::type('Members\\Domain\\Event\\ReaderEvents', 'CARD_ISSUED'), ['id' => 'r1', 'cardNumber' => 'C1', 'validUntil' => '2027-01-01'])], 'seed', 'populated');
        $service = self::NS . '\\Members\\Application\\ReaderService';
        $policy = self::NS . '\\Members\\Policy\\BlockOnFeePolicy';
        $policy = new $policy(new $service($store));
        $fanout = $this->fanout();
        $this->add($fanout, 'block_on_fee', '/fine', -1, $policy->onBlockOnFee(...));

        $charged = self::type('Fines\\Domain\\Event\\FineEvents', 'FINE_CHARGED');
        $fanout->deliverAll([
            self::entry(10, '/fine/f1', $charged, ['id' => 'f1', 'readerId' => 'r1']),
            self::entry(11, '/fine/f2', $charged, ['id' => 'f2', 'readerId' => 'r1']),
        ]);

        // the second fee finds the reader blocked by the first, which the policy takes as a final refusal
        self::assertCount(1, self::stored(self::type('Members\\Domain\\Event\\ReaderEvents', 'READER_BLOCKED')));
        self::assertSame(11, $fanout->cursor('block_on_fee'));
    }

    // ---- a reaction handed in again has one effect ---------------------------------------

    /** @return list<array{0: int, 1: string, 2: string, 3: object}> check-outs of $count copies */
    private static function checkOuts(int $count): array
    {
        $burst = [];
        for ($i = 0; $i < $count; $i++) {
            $burst[] = self::entry($i, '/copy/c' . $i, self::type('Circulation\\Domain\\Event\\CopyEvents', 'COPY_CHECKED_OUT'), ['id' => 'c' . $i, 'readerId' => 'r' . $i, 'email' => 'r' . $i . '@example.org', 'title' => 'Momo', 'dueAt' => '2026-02-01', 'remindAt' => '2026-01-25']);
        }

        return $burst;
    }

    /** A worker as it starts: its own store, service and policy, and the cursor it finds. */
    private function loanLane(int $cursor, ?\Closure $advance = null): Fanout
    {
        $store = self::store();
        $service = self::NS . '\\Circulation\\Application\\LoanService';
        $policy = self::NS . '\\Circulation\\Policy\\OpenLoanOnCheckOutPolicy';
        $policy = new $policy(new $service($store));
        $fanout = $this->fanout(new FailureRule(null, static function (): void {
        }, null, static function (): void {
        }));
        $this->add($fanout, 'open_loan_on_check_out', '/copy', $cursor, $policy->onOpenLoanOnCheckOut(...), $advance);

        return $fanout;
    }

    /** Catches a policy whose command mints a new aggregate each time its event is handed in: a crash before the cursor moved doubles it. */
    public function testAReactionHandedInAgainAfterACrashHasOneEffect(): void
    {
        $opened = self::type('Circulation\\Domain\\Event\\LoanEvents', 'LOAN_OPENED');
        // the pass ran and its write is in; the worker died before the cursor was saved
        $this->loanLane(-1)->deliverAll(self::checkOuts(12));
        self::assertCount(12, self::stored($opened));
        $subjects = array_map(static fn (object $e): string => $e->subject, Client::$events);

        $moves = [];
        $restarted = $this->loanLane(-1, static function (int $at) use (&$moves): void {
            $moves[] = $at;
        });
        $restarted->deliverAll(self::checkOuts(12));

        self::assertCount(12, self::stored($opened), 'one loan per check-out, however often the event is handed in');
        self::assertSame($subjects, array_map(static fn (object $e): string => $e->subject, Client::$events), 'the replay minted the same ids and wrote nothing');
        self::assertSame(11, $restarted->cursor('open_loan_on_check_out'), 'and the lane is past the events');
        self::assertSame(11, end($moves));
        self::assertSame([], array_filter($this->log, static fn (string $line): bool => str_contains($line, 'halted')));
    }

    /** Catches a write that is in the store but answered as failed (a timeout), sent again as new reactions. */
    public function testAWriteThatWasStoredButAnsweredAsFailedIsNotSentTwice(): void
    {
        $opened = self::type('Circulation\\Domain\\Event\\LoanEvents', 'LOAN_OPENED');
        Client::$afterWrite = static function (): void {
            throw new \RuntimeException('Operation timed out after 30001 milliseconds');
        };
        $lane = $this->loanLane(-1);
        $lane->deliverAll(self::checkOuts(5));

        self::assertCount(5, self::stored($opened), 'the five loans of the write that was in, and no second set');
        self::assertSame(4, $lane->cursor('open_loan_on_check_out'));
    }

    /** Catches a command of a process manager or policy that is applied again when it is sent again. */
    public function testACommandSentAgainWithItsCausationChangesNothing(): void
    {
        $store = self::store();
        $service = self::NS . '\\Circulation\\Application\\LoanService';
        $service = new $service($store);
        $open = self::NS . '\\Circulation\\Domain\\Command\\OpenLoan';
        $renew = self::NS . '\\Circulation\\Domain\\Command\\RenewLoan';
        $id = $service->runOpenLoan(new $open('c1', 'r1', 'r1@example.org', 'Momo', '2026-02-01', '2026-01-25'), 'corr');

        // a renewal may follow a renewal, so only its causation tells a second sending from a second renewal
        $service->runRenewLoan(new $renew($id, '2026-03-01', '2026-02-22'), 'corr', 'cmd-7');
        $service->runRenewLoan(new $renew($id, '2026-03-01', '2026-02-22'), 'corr', 'cmd-7');
        $renewed = self::type('Circulation\\Domain\\Event\\LoanEvents', 'LOAN_RENEWED');
        self::assertCount(1, self::stored($renewed), 'sent twice, applied once');
        self::assertSame('cmd-7', Client::$events[1]->data['nimbusMeta']['causationid']);

        $service->runRenewLoan(new $renew($id, '2026-04-01', '2026-03-25'), 'corr', 'cmd-8');
        self::assertCount(2, self::stored($renewed), 'another cause is another command');
        self::assertArrayNotHasKey('causationid', Client::$events[0]->data['nimbusMeta'], 'a client\'s command carries no causation');

        // a create minted from the causation: the second sending answers the first one's id
        $first = $service->runOpenLoan(new $open('c2', 'r2', 'r2@example.org', 'Krabat', '2026-02-01', '2026-01-25'), 'corr', 'cmd-9');
        $again = $service->runOpenLoan(new $open('c2', 'r2', 'r2@example.org', 'Krabat', '2026-02-01', '2026-01-25'), 'corr', 'cmd-9');
        self::assertSame($first, $again);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first, 'a UUIDv5 of the causation');
        self::assertCount(2, self::stored(self::type('Circulation\\Domain\\Event\\LoanEvents', 'LOAN_OPENED')));
    }

    /** Catches a process manager's command that reaches the write side without what caused it. */
    public function testAnEmittedCommandCarriesItsCausationToTheWriteSide(): void
    {
        $files = Fixtures::files('trials', 'esdb');
        self::assertStringContainsString('$request->attributes->set(Causation::ATTRIBUTE, $commandId);', $files['src/Shared/Process/KernelCommandBus.php']);
        $controller = $files['src/Billing/Api/BillingController.php'];
        self::assertStringContainsString('$correlationId, $this->causation($request));', $controller);
        self::assertStringContainsString('$request->attributes->get(Causation::ATTRIBUTE)', $controller, 'read off the request\'s attributes, which no client can set');
        self::assertStringNotContainsString('headers->get(\'X-Causation', $controller);

        $policy = Fixtures::files('library', 'esdb')['src/Circulation/Policy/OpenLoanOnCheckOutPolicy.php'];
        self::assertStringContainsString("Causation::causationId('policy_open_loan_on_check_out_1', \$event->id)", $policy);
    }

    // ---- what the generator emits ----------------------------------------------------------

    /** Catches an observe worker that reads the stream one event per pass, holds reactions back as one write, or reads and decodes outside the failure rule. */
    public function testTheObserveWorkerPassesBurstsUnderTheRuleAndSendsEachReactionAlone(): void
    {
        $observe = Fixtures::files('library', 'esdb')['src/Shared/Console/ObserveCommand.php'];
        $loop = (string) file_get_contents(dirname(__DIR__, 2) . '/runtime/Shared/Subscription/Fanout.php');
        $loop = substr($loop, (int) strpos($loop, 'public function follow('));
        self::assertStringContainsString('return $fanout->follow($this->stream);', $observe);
        self::assertStringContainsString('$stream->take(Budget::FEED_PAGE, $busy ? self::SAVE_EVERY_MS : Budget::POLL_INTERVAL_MS)', $loop);
        self::assertStringNotContainsString('BURST', $observe, 'no cap of its own');
        self::assertStringContainsString('$burst = $this->read(function () use ($stream, $after, $busy, &$open): array {', $loop, 'opening and reading the stream is a step under the rule');
        self::assertStringContainsString('$this->settle($this->pauseMs());', $loop, 'the pause before the next read is the rule\'s');
        self::assertStringNotContainsString('catch (', substr($loop, 0, (int) strpos($loop, '    /**')), 'no failure of the loop is caught outside the rule');
        self::assertStringContainsString('$this->dispatchAll($burst);', $loop);
        self::assertStringNotContainsString('observeEvents(', $observe, 'the SDK stream hands over one event per round');
        // decoding is a step of the subscription; no store is handed over to hold reactions back
        self::assertStringContainsString("static fn (array \$event) => EventSchema::decode(\$event, EventTypes::FIELDS),\n                \$handle,\n                \$key,\n            );", $observe);
        self::assertStringNotContainsString('eventStore', $observe);
        self::assertStringContainsString("'titles_1' => [\$this->titlesProjector, \$this->titlesProjector->keyTitles(...), \$this->titlesProjector->projectTitles(...)],", $observe);
        self::assertStringContainsString("'policy_stock_first_copy_1' => [\$this->stockFirstCopyPolicy, \$this->stockFirstCopyPolicy->keyStockFirstCopy(...), \$this->stockFirstCopyPolicy->onStockFirstCopy(...)],", $observe);
        foreach (['esdb', 'pg'] as $target) {
            $files = Fixtures::files('library', $target);
            self::assertStringNotContainsString('WriteBatch', $files['src/Shared/EventStore/EventStore.php'], $target . ': the store sends every append as it comes');
            self::assertStringNotContainsString('function hold(', $files['src/Shared/EventStore/EventStore.php'], $target);
            self::assertArrayNotHasKey('src/Shared/Subscription/WriteBatch.php', $files, $target);
            self::assertArrayNotHasKey('src/Shared/Subscription/RunsAlone.php', $files, $target);
        }
    }

    /** Catches an emitted closure declared static that uses its object: it fails on its first call, in a worker no unit test starts. */
    public function testNoEmittedStaticClosureUsesItsObject(): void
    {
        $checked = 0;
        foreach (['library', 'trials', 'external-systems'] as $example) {
            foreach (['esdb', 'pg'] as $target) {
                foreach (Fixtures::files($example, $target) as $path => $source) {
                    if (!str_ends_with($path, '.php')) {
                        continue;
                    }
                    $checked++;
                    self::assertDoesNotMatchRegularExpression('/static fn \([^)]*\)(: [^ ]+)? => [^;,]*\$this\b/', $source, $example . ' ' . $target . ' ' . $path);
                }
            }
        }
        self::assertGreaterThan(300, $checked);
    }

    /** Catches a process worker that holds a pass's commands back as one write, and a pass that reads every instance to find the few it needs. */
    public function testTheProcessWorkerSendsEachCommandAloneAndFindsItsInstancesByIndex(): void
    {
        foreach (['esdb', 'pg'] as $target) {
            $files = Fixtures::files('library', $target);
            self::assertStringContainsString('$this->subscriptions, $log, $rule);', $files['src/Shared/Process/ProcessWorkerCommand.php'], $target);
            self::assertStringNotContainsString('EventStore', $files['src/Shared/Process/ProcessWorkerCommand.php'], $target);
        }
        $mongo = (string) file_get_contents(dirname(__DIR__, 2) . '/runtime/Shared/Process/MongoProcessStore.php');
        self::assertStringContainsString("createIndex(['halted' => 1, '_id' => 1])", $mongo);
        self::assertStringContainsString("createIndex(['nextDue' => 1])", $mongo);
        self::assertStringContainsString("['sort' => \$sort] + (\$limit === null ? [] : ['limit' => \$limit])", $mongo, 'a pass reads a page, never every pending instance');
        self::assertStringContainsString("['halted' => self::LIVE, 'outbox.0' => ['\$exists' => true]", $mongo, 'a halted instance is not pending');
    }

    // ---- the stream hands over what has arrived ---------------------------------------------

    private static function stream(string $scenario): EventStream
    {
        if (!function_exists('curl_multi_init') || !function_exists('proc_open')) {
            self::markTestSkipped('needs ext-curl and proc_open');
        }
        if (self::$server === null) {
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
            fclose($probe);
            self::$router = (string) tempnam(sys_get_temp_dir(), 'observe-stand-in');
            file_put_contents(self::$router, self::ROUTER);
            self::$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, self::$router], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
            self::$serverUrl = 'http://127.0.0.1:' . $port;
            for ($try = 0; $try < 100 && @fsockopen('127.0.0.1', $port) === false; $try++) {
                usleep(50_000);
            }
        }

        // the store's own stream, emitted beside its EventStore and the connection that holds its stall bound
        require_once dirname(__DIR__, 2) . '/runtime/Stores/Esdb/StoreConnection.php';
        require_once dirname(__DIR__, 2) . '/runtime/Stores/Esdb/EventStream.php';

        return new EventStream(self::$serverUrl . '/' . $scenario, 'secret');
    }

    /** A stand-in for the observe route: each scenario streams NDJSON lines the way the store does. */
    private const ROUTER = <<<'PHP'
        <?php
        $scenario = explode('/', trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'))[0];
        if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer secret') {
            http_response_code(401);
            header('Content-Type: text/plain');
            echo 'unauthorized';
            return;
        }
        header('Content-Type: application/x-ndjson');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $send = static function (string $text): void {
            echo $text;
            flush();
        };
        $event = static fn (int $id, array $data = []): string => json_encode(['type' => 'event', 'payload' => ['id' => (string) $id, 'subject' => '/t/' . $id, 'type' => 'app.t.made', 'time' => '2026-01-01T00:00:00Z', 'data' => $data]]) . "\n";
        $idle = static function () use ($send): void {
            for ($i = 0; $i < 100 && !connection_aborted(); $i++) {
                usleep(100_000);
                $send("{\"type\":\"heartbeat\"}\n");
            }
        };
        switch ($scenario) {
            case 'bursts':
                $send($event(1) . $event(2) . $event(3) . $event(4) . $event(5));
                usleep(700_000);
                $send("{\"type\":\"heartbeat\"}\n" . $event(6) . $event(7));
                $idle();
                break;
            case 'split':
                $line = $event(1);
                $send(substr($line, 0, 20));
                usleep(300_000);
                $send(substr($line, 20) . $event(2));
                $idle();
                break;
            case 'request':
                $send($event(1, ['body' => json_decode((string) file_get_contents('php://input'), true), 'path' => $_SERVER['REQUEST_URI']]));
                $idle();
                break;
            case 'error':
                $send($event(1) . "{\"type\":\"error\",\"payload\":{\"error\":\"lower bound is unknown\"}}\n");
                $idle();
                break;
            case 'ends':
                $send($event(1));
                break;
            case 'silent':
                // the connection stays open and nothing comes, not even the heartbeat (a paused store)
                $send($event(1));
                for ($i = 0; $i < 200 && !connection_aborted(); $i++) {
                    usleep(100_000);
                }
                break;
        }
        PHP;

    /** Catches a reader that hands over one event per call, more than asked for, or events out of order. */
    public function testTheStreamHandsOverEveryEventThatHasArrivedUpToTheCap(): void
    {
        $stream = self::stream('bursts');
        $stream->observe('/t', -1);
        $ids = static fn (array $events): array => array_map(static fn (array $e): string => $e['id'], $events);

        self::assertSame(['1', '2'], $ids($stream->take(2, 5000)), 'the cap holds; the rest waits');
        self::assertSame(['3', '4', '5'], $ids($stream->take(200, 5000)), 'what arrived together is one burst');
        $started = microtime(true);
        self::assertSame(['6', '7'], $ids($stream->take(200, 5000)), 'with none there it waits for the next, past a heartbeat');
        self::assertLessThan(4.0, microtime(true) - $started, 'and returns when they arrive, not at the end of the wait');
        self::assertSame([], $stream->take(200, 150), 'an idle stream answers empty after the wait');
        $stream->close();
    }

    /** Catches a reader that parses a line before all of it has arrived. */
    public function testALineSplitOverTwoChunksArrivesWhole(): void
    {
        $stream = self::stream('split');
        $stream->observe('/t', -1);
        $events = $stream->take(200, 5000);
        self::assertSame(['/t/1', '/t/2'], array_column($events, 'subject'));
        $stream->close();
    }

    /** Catches a stream opened without the subject, the recursion or the cursor to resume after. */
    public function testItObservesTheSubjectRecursivelyAfterTheCursor(): void
    {
        $stream = self::stream('request');
        $stream->observe('/copy', 41);
        $first = $stream->take(1, 5000)[0]['data'];
        self::assertSame(['subject' => '/copy', 'options' => ['recursive' => true, 'lowerBound' => ['id' => '41', 'type' => 'exclusive']]], $first['body']);
        self::assertStringEndsWith('/api/v1/observe-events', $first['path']);

        $stream->observe('/', -1);
        self::assertSame(['subject' => '/', 'options' => ['recursive' => true]], $stream->take(1, 5000)[0]['data']['body'], 'from the start: no lower bound');
        $stream->close();
    }

    /** Catches a stream that waits for ever on a store that keeps the connection and sends nothing (10 s, as nimbus). */
    public function testASilentStreamEndsAsTransientAfterTheStallBound(): void
    {
        $stream = self::stream('silent');
        $stream->observe('/t', -1);
        self::assertSame(['1'], array_column($stream->take(200, 5000), 'id'));
        $heard = microtime(true);
        $error = null;
        while ($error === null && microtime(true) - $heard < 18) {
            try {
                self::assertSame([], $stream->take(200, 1000));
            } catch (\RuntimeException $e) {
                $error = $e;
            }
        }
        $took = microtime(true) - $heard;

        self::assertInstanceOf(TransientFailure::class, $error, sprintf('nothing ended the stream after %.1f s', $took));
        self::assertGreaterThan(9.5, $took);
        self::assertLessThan(12.0, $took);
    }

    /** Catches a failed stream that loses the events before the failure, or reads on as if it were alive. */
    public function testAStreamThatFailsHandsOverItsEventsFirstThenThrows(): void
    {
        foreach (['error' => 'lower bound is unknown', 'ends' => 'Observe stream ended'] as $scenario => $message) {
            $stream = self::stream($scenario);
            $stream->observe('/t', -1);
            self::assertSame(['1'], array_column($stream->take(200, 5000), 'id'), $scenario);
            try {
                $stream->take(200, 5000);
                self::fail($scenario . ': the dead stream answered');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        // the store closing the stream or answering an error line both end it for now: read again later (blueprint observe)
        foreach (['ends' => true, 'error' => true] as $scenario => $transient) {
            $stream = self::stream($scenario);
            $stream->observe('/t', -1);
            $stream->take(200, 5000);
            try {
                $stream->take(200, 5000);
            } catch (\RuntimeException $e) {
                self::assertSame($transient, $e instanceof TransientFailure, $scenario);
            }
        }

        $refused = new EventStream(self::$serverUrl . '/bursts', 'wrong');
        $refused->observe('/t', -1);
        try {
            $refused->take(200, 5000);
            self::fail('a refused stream answered');
        } catch (\RuntimeException $e) {
            self::assertSame(401, $e->getCode());
            self::assertStringContainsString('unauthorized', $e->getMessage());
            self::assertNotInstanceOf(TransientFailure::class, $e, 'a refused token counts towards the halt');
        }
    }
}

final class HookedCursors implements Cursors
{
    /** @var array<string, int> */
    private array $positions = [];
    /** @var array<string, \Closure|null> */
    private array $hooks = [];

    public function seed(string $id, int $cursor, ?\Closure $advance): void
    {
        // a worker as it starts finds this cursor, whatever an earlier one saved
        unset($this->positions[$id]);
        if ($cursor >= 0) {
            $this->positions[$id] = $cursor;
        }
        $this->hooks[$id] = $advance;
    }

    public function position(string $id): ?int
    {
        return $this->positions[$id] ?? null;
    }

    public function advance(string $id, int $position): void
    {
        if (isset($this->hooks[$id])) {
            ($this->hooks[$id])($position);
        }
        $this->positions[$id] = max($this->positions[$id] ?? -1, $position);
    }

    public function ensure(string $id, int $start): void
    {
        if (!array_key_exists($id, $this->positions) && $start >= 0) {
            $this->positions[$id] = $start;
        }
    }
}
