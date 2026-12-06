<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;
use Thenativeweb\Eventsourcingdb\Client;

/**
 * symfony-eventsourcingdb: a mutate decides on the subject as it read it, so its write holds only
 * while the subject is still on that event. The emitted copy service runs against a stand-in store
 * in which another writer checks the copy out between the read and the write.
 */
final class LostUpdateTest extends TestCase
{
    private const NS = 'LostUpdateTest';
    private const COPY = '/copy/c1';

    public static function setUpBeforeClass(): void
    {
        EsdbStandIn::define();
        $files = Fixtures::files('library', 'esdb');
        foreach ([
            'src/Shared/DomainViolation.php', 'src/Shared/IllegalTransition.php', 'src/Shared/ConcurrencyViolation.php', 'src/Shared/MalformedSubject.php', 'src/Shared/SubjectNotPristine.php',
            'src/Shared/EventStore/DomainEvent.php', 'src/Shared/EventStore/EventTypes.php', 'src/Shared/EventStore/SchemaMismatch.php', 'src/Shared/EventStore/EventSchema.php', 'src/Shared/EventStore/StoredEvent.php', 'src/Shared/EventStore/Write.php', 'src/Shared/EventStore/UndecodableEvent.php', 'src/Shared/EventStore/BoundaryCondition.php', 'src/Shared/EventStore/StoreConnection.php', 'src/Shared/Subscription/TransientFailure.php', 'src/Shared/Subscription/Failure.php', 'src/Shared/EventStore/EventStore.php',
            'src/Circulation/Domain/Event/CopyEvents.php', 'src/Circulation/Domain/CopyState.php', 'src/Circulation/Domain/Copy.php',
            'src/Circulation/Domain/Command/CheckOutCopy.php', 'src/Circulation/Application/CopyService.php',
        ] as $path) {
            EsdbStandIn::load($files, self::NS, $path);
        }
    }

    protected function setUp(): void
    {
        Client::reset();
        $event = self::NS . '\\Shared\\EventStore\\DomainEvent';
        self::store()->append(self::COPY, [new $event(self::type('COPY_ADDED'), ['id' => 'c1', 'title' => 'Momo', 'status' => 'available'])], 'seed', 'pristine');
    }

    private static function type(string $name): string
    {
        return constant(self::NS . '\\Circulation\\Domain\\Event\\CopyEvents::' . $name);
    }

    private static function store(): object
    {
        $class = self::NS . '\\Shared\\EventStore\\EventStore';

        $connection = self::NS . '\\Shared\\EventStore\\StoreConnection';

        return new $class(new $connection('http://store', 'token'), 'https://test');
    }

    private static function checkOut(string $reader): void
    {
        $service = self::NS . '\\Circulation\\Application\\CopyService';
        $command = self::NS . '\\Circulation\\Domain\\Command\\CheckOutCopy';
        (new $service(self::store()))->runCheckOutCopy(new $command('c1', $reader, $reader . '@example.org', '2026-12-01T00:00:00+00:00', '2026-11-30T00:00:00+00:00'), 'corr');
    }

    /** @return list<string> the readers the copy was checked out to, in store order */
    private static function checkouts(): array
    {
        $readers = [];
        foreach (Client::$events as $event) {
            if ($event->type === self::type('COPY_CHECKED_OUT')) {
                $readers[] = $event->data['payload']['readerId'];
            }
        }

        return $readers;
    }

    /** Catches a write that only asks for a populated subject: both check-outs of one copy got through. */
    public function testACheckOutThatLostItsCopyToAnotherIsRefused(): void
    {
        Client::$beforeWrite = static fn () => self::checkOut('rival');

        try {
            self::checkOut('late');
            self::fail('the late check-out was accepted');
        } catch (\RuntimeException $e) {
            // it decided again on the newer state, where the copy is on loan
            self::assertInstanceOf(self::NS . '\\Shared\\IllegalTransition', $e, $e->getMessage());
            self::assertSame('check-out-copy is not allowed while "on-loan"', $e->getMessage());
        }
        self::assertSame(['rival'], self::checkouts());
    }

    /** Catches a write tied to a stale event id: an uncontended check-out must still go through. */
    public function testAnUncontendedCheckOutIsAccepted(): void
    {
        self::checkOut('only');

        self::assertSame(['only'], self::checkouts());
    }

    /** Catches a create on an existing subject answered as CONCURRENCY_CONFLICT "conflicting write on ...". */
    public function testACreateOnASubjectWithEventsIsSubjectNotPristine(): void
    {
        $event = self::NS . '\\Shared\\EventStore\\DomainEvent';
        try {
            self::store()->append(self::COPY, [new $event(self::type('COPY_ADDED'), ['id' => 'c1'])], 'again', 'pristine');
            self::fail('a second create on the subject was accepted');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::NS . '\\Shared\\SubjectNotPristine', $e, $e->getMessage());
            self::assertSame('Subject /copy/c1 already has events', $e->getMessage());
            self::assertSame(['errorCode' => 'SUBJECT_NOT_PRISTINE'], $e->details());
        }
    }

    /** Catches the loser of two same-id creates getting the store's bare 409 as a lost race instead of the family answer. */
    public function testTheLoserOfConcurrentSameIdCreatesIsSubjectNotPristine(): void
    {
        $event = self::NS . '\\Shared\\EventStore\\DomainEvent';
        Client::$beforeWrite = static fn () => self::store()->append('/copy/c9', [new $event(self::type('COPY_ADDED'), ['id' => 'c9'])], 'rival', 'pristine');
        try {
            self::store()->append('/copy/c9', [new $event(self::type('COPY_ADDED'), ['id' => 'c9'])], 'late', 'pristine');
            self::fail('both creates were accepted');
        } catch (\RuntimeException $e) {
            self::assertSame('SUBJECT_NOT_PRISTINE', $e->errorCode(), $e->getMessage());
            self::assertSame('Subject /copy/c9 already has events', $e->getMessage());
        }
    }

    /** Catches a 409 the store's schema answers being read as a lost race and decided again for ever (1002 section 14). */
    public function testASchemaConflictIsTheStoresRefusalNotALostRace(): void
    {
        $event = self::NS . '\\Shared\\EventStore\\DomainEvent';
        Client::$beforeWrite = static function (): never {
            throw new \RuntimeException('Failed to write events, schema conflict: event data does not match the schema of its type', 409);
        };
        try {
            self::store()->append('/copy/c7', [new $event(self::type('COPY_ADDED'), ['id' => 'c7'])], 'refused', 'pristine');
            self::fail('the refused write was accepted');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(self::NS . '\\Shared\\ConcurrencyViolation', $e, $e->getMessage());
            self::assertStringContainsString('schema conflict', $e->getMessage());
            self::assertFalse(\App\Shared\Subscription\Failure::isTransient($e));
        }
    }

    /** Catches a retry that never ends, or one that gives up with something other than the conflict 409. */
    public function testASubjectThatKeepsMovingEndsInAConcurrencyConflict(): void
    {
        $moves = 0;
        $move = static function () use (&$move, &$moves): void {
            $moves++;
            // another writer touches the copy without changing its status, before every write
            Client::$events[] = new \Thenativeweb\Eventsourcingdb\CloudEvent((string) count(Client::$events), self::COPY, self::type('COPY_SHELVED'), ['payload' => ['id' => 'c1', 'status' => 'available'], 'nimbusMeta' => []], new \DateTimeImmutable());
            Client::$beforeWrite = $move;
        };
        Client::$beforeWrite = $move;

        $start = hrtime(true);
        try {
            self::checkOut('late');
            self::fail('the check-out was accepted on a moving subject');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::NS . '\\Shared\\ConcurrencyViolation', $e, $e->getMessage());
            self::assertSame('CONCURRENCY_CONFLICT', $e->errorCode());
            // the family message, not "conflicting write on ..."
            self::assertSame('check-out-copy lost 3 concurrent writes', $e->getMessage());
            self::assertSame(['errorCode' => 'CONCURRENCY_CONFLICT', 'command' => 'check-out-copy'], $e->details());
        }
        self::assertSame(3, $moves);
        self::assertSame([], self::checkouts());
        self::assertGreaterThanOrEqual(15_000_000, hrtime(true) - $start, 'a jittered pause (5 ms, then 10 ms and up) before each new decision');
    }
}
