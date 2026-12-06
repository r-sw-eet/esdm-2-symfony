<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;
use Thenativeweb\Eventsourcingdb\Client;
use Thenativeweb\Eventsourcingdb\CloudEvent;

/**
 * symfony-eventsourcingdb: a 0007 boundary write carries the subject's own precondition and the
 * boundary's, and the store answers either failure with the same bare 409. The emitted loan and
 * reader services run against a stand-in store with a rival writer between the read and the write.
 */
final class GuardedWriteTest extends TestCase
{
    private const NS = 'GuardedWriteTest';
    private const LOAN = '/loan/l1';

    public static function setUpBeforeClass(): void
    {
        EsdbStandIn::define();
        if (!class_exists('Symfony\\Component\\Uid\\Uuid')) {
            eval('namespace Symfony\\Component\\Uid; final class Uuid { public static function v7(): self { return new self(); } public function toRfc4122(): string { return bin2hex(random_bytes(8)); } }');
        }
        $files = Fixtures::files('library', 'esdb');
        foreach ([
            'src/Shared/DomainViolation.php', 'src/Shared/IllegalTransition.php', 'src/Shared/GuardViolation.php',
            'src/Shared/ConcurrencyViolation.php', 'src/Shared/InvariantViolation.php', 'src/Shared/Boundary/Boundaries.php', 'src/Shared/EventStore/Write.php', 'src/Shared/MalformedSubject.php', 'src/Shared/SubjectNotPristine.php',
            'src/Shared/EventStore/DomainEvent.php', 'src/Shared/EventStore/EventTypes.php', 'src/Shared/EventStore/SchemaMismatch.php', 'src/Shared/EventStore/EventSchema.php', 'src/Shared/EventStore/StoredEvent.php', 'src/Shared/EventStore/UndecodableEvent.php', 'src/Shared/EventStore/BoundaryCondition.php', 'src/Shared/EventStore/StoreConnection.php', 'src/Shared/Subscription/TransientFailure.php', 'src/Shared/Subscription/Failure.php', 'src/Shared/EventStore/EventStore.php',
            'src/Circulation/Domain/Event/LoanEvents.php', 'src/Circulation/Domain/LoanState.php', 'src/Circulation/Domain/Loan.php',
            'src/Circulation/Domain/Command/RenewLoan.php', 'src/Circulation/Boundary/AtMostTwoRenewalsBoundary.php',
            'src/Circulation/Application/LoanService.php',
            'src/Members/Domain/Event/ReaderEvents.php', 'src/Members/Domain/ReaderState.php', 'src/Members/Domain/Reader.php',
            'src/Members/Domain/Command/RegisterReader.php', 'src/Members/Boundary/OneCardPerEmailBoundary.php',
            'src/Members/Application/ReaderService.php',
        ] as $path) {
            EsdbStandIn::load($files, self::NS, $path);
        }
    }

    protected function setUp(): void
    {
        Client::reset();
        self::put(self::LOAN, 'LOAN_OPENED', ['id' => 'l1', 'copyId' => 'c1', 'readerId' => 'r1', 'email' => 'r1@example.org', 'title' => 'Momo', 'dueAt' => '2026-12-01', 'remindAt' => '2026-11-28', 'status' => 'on-loan']);
    }

    /** @param array<string, mixed> $payload */
    private static function put(string $subject, string $type, array $payload): void
    {
        $events = str_starts_with($subject, '/reader') ? 'Members\\Domain\\Event\\ReaderEvents' : 'Circulation\\Domain\\Event\\LoanEvents';
        Client::$events[] = new CloudEvent((string) count(Client::$events), $subject, constant(self::NS . '\\' . $events . '::' . $type), ['payload' => $payload, 'nimbusMeta' => []], new \DateTimeImmutable());
    }

    private static function renewed(string $subject = self::LOAN): void
    {
        self::put($subject, 'LOAN_RENEWED', ['id' => 'l1', 'dueAt' => '2026-12-15', 'remindAt' => '2026-12-12', 'status' => 'on-loan']);
    }

    private static function store(): object
    {
        $class = self::NS . '\\Shared\\EventStore\\EventStore';

        $connection = self::NS . '\\Shared\\EventStore\\StoreConnection';

        return new $class(new $connection('http://store', 'token'), 'https://test');
    }

    private static function renew(): void
    {
        $service = self::NS . '\\Circulation\\Application\\LoanService';
        $command = self::NS . '\\Circulation\\Domain\\Command\\RenewLoan';
        (new $service(self::store()))->runRenewLoan(new $command('l1', '2026-12-29', '2026-12-26'), 'corr');
    }

    /** Arms a rival that writes before every one of the next writes, and counts its moves. */
    private static function rival(\Closure $write, int &$moves): void
    {
        $again = static function (array $candidates) use (&$again, &$moves, $write): void {
            $moves++;
            $write($candidates);
            Client::$beforeWrite = $again;
        };
        Client::$beforeWrite = $again;
    }

    private static function renewals(): int
    {
        return count(array_filter(Client::$events, static fn (CloudEvent $e): bool => str_ends_with($e->type, 'loan-renewed')));
    }

    /** Catches a guarded write lost three times answered otherwise than the family's mutate_checked: CONCURRENT_WRITE on the boundary it touched. */
    public function testALoanThatKeepsMovingEndsInAConcurrentWriteOnItsBoundary(): void
    {
        $moves = 0;
        self::rival(static fn () => self::put(self::LOAN, 'BORROWER_REMINDED', ['id' => 'l1', 'email' => 'r1@example.org', 'title' => 'Momo', 'dueAt' => '2026-12-01', 'status' => 'reminded']), $moves);

        try {
            self::renew();
            self::fail('the renewal was accepted on a moving loan');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::NS . '\\Shared\\InvariantViolation', $e, $e->getMessage());
            self::assertSame(['errorCode' => 'CONCURRENT_WRITE', 'command' => 'renew-loan', 'boundary' => 'at-most-two-renewals'], $e->details());
        }
        self::assertSame(3, $moves);
        self::assertSame(0, self::renewals());
    }

    /** Catches a boundary that kept moving answered as "lost three concurrent writes" instead of the 0007 §6 message. */
    public function testABoundaryLostThreeTimesIsAConcurrentWrite(): void
    {
        $class = self::NS . '\\Shared\\InvariantViolation';
        $e = new $class('renew-loan', 'at-most-two-renewals', null);

        self::assertSame('renew-loan lost 3 concurrent writes on at-most-two-renewals', $e->getMessage());
        self::assertSame(['errorCode' => 'CONCURRENT_WRITE', 'command' => 'renew-loan', 'boundary' => 'at-most-two-renewals'], $e->details());
        self::assertTrue(\App\Shared\Subscription\Failure::isTransient($e), 'a policy retries it');
    }

    /** Catches giving up on the first lost race: a loan that moved once is renewed on the newer state. */
    public function testALoanThatMovedOnceIsRenewed(): void
    {
        Client::$beforeWrite = static fn () => self::put(self::LOAN, 'BORROWER_REMINDED', ['id' => 'l1', 'email' => 'r1@example.org', 'title' => 'Momo', 'dueAt' => '2026-12-01', 'status' => 'reminded']);

        self::renew();

        self::assertSame(1, self::renewals());
    }

    /** Catches refusing a changed boundary without reading it again: the fresh read still holds. */
    public function testABoundaryThatChangedButStillHoldsIsWrittenOnTheFreshRead(): void
    {
        Client::$beforeWrite = static fn () => self::renewed('/archive/l1');

        self::renew();

        self::assertSame(2, self::renewals());
    }

    /** Catches answering a broken boundary as a lost race: the fresh read has three renewals. */
    public function testABoundaryThatTheFreshReadBreaksIsAnInvariantViolation(): void
    {
        self::renewed();
        Client::$beforeWrite = static fn () => self::renewed('/archive/l1');

        try {
            self::renew();
            self::fail('a third renewal was accepted');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::NS . '\\Shared\\InvariantViolation', $e, $e->getMessage());
            self::assertSame('INVARIANT_VIOLATION', $e->errorCode());
            self::assertSame('two-renewals', $e->invariant);
        }
        self::assertSame(2, self::renewals());
    }

    /** Catches a guarded create that retries a taken subject, answering it as a boundary refusal or a CONCURRENCY_CONFLICT. */
    public function testARegistrationWhoseSubjectWasTakenIsSubjectNotPristine(): void
    {
        $moves = 0;
        self::rival(static fn (array $candidates) => self::put($candidates[0]->subject, 'READER_REGISTERED', ['name' => 'Rival', 'email' => 'rival@example.org']), $moves);
        $service = self::NS . '\\Members\\Application\\ReaderService';
        $command = self::NS . '\\Members\\Domain\\Command\\RegisterReader';

        try {
            (new $service(self::store()))->runRegisterReader(new $command('Late', 'late@example.org'), 'corr');
            self::fail('the registration was accepted on a taken subject');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::NS . '\\Shared\\SubjectNotPristine', $e, $e->getMessage());
            self::assertSame(['errorCode' => 'SUBJECT_NOT_PRISTINE'], $e->details());
            self::assertMatchesRegularExpression('#^Subject /reader/[^ ]+ already has events$#', $e->getMessage());
        }
        self::assertSame(1, $moves);
    }
}
