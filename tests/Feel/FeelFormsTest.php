<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Feel;

use App\Shared\Boundary\Boundaries;
use App\Shared\EventStore\DomainEvent;
use App\Shared\EventStore\StoredEvent;
use App\Shared\Process\ProcessRunner;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * 0002 in the emitted runtime: every FEEL form drives the generated app's own code (the emitted
 * boundary, process manager and decide functions with the shared runtime), so a form that miscompiles
 * fails here and not only in the compiler's text.
 */
final class FeelFormsTest extends TestCase
{
    public function test0007InvariantWithCountArithmeticRefusesAndFreesThroughTheEmittedModule(): void
    {
        $files = Fixtures::files('users', 'pg');
        self::loadShared($files);
        $boundary = Fixtures::load($files['src/Identity/Boundary/OneUserPerEmailBoundary.php'], 'App\\Identity\\Boundary', 'OneUserPerEmailBoundary');
        $registered = static fn (string $id): DomainEvent => new DomainEvent('accounts.user.registered', ['id' => $id, 'email' => 'a@x.de']);
        $stored = static fn (string $type, string $id, int $position): StoredEvent => new StoredEvent((string) $position, '/user/' . $id, $type, ['id' => $id, 'email' => 'a@x.de'], 'c', new \DateTimeImmutable());

        $first = Boundaries::plan($boundary, [$registered('u1')]);
        $second = Boundaries::plan($boundary, [$registered('u2')]);
        self::assertSame([['email' => 'a@x.de']], $second);
        self::assertNull(Boundaries::check($boundary, $first[0], [], [$registered('u1')]), 'the first registration holds');
        $history = [$stored('accounts.user.registered', 'u1', 1)];
        self::assertSame('at-most-one-user', Boundaries::check($boundary, $second[0], $history, [$registered('u2')]), 'the second registration breaks the invariant');
        $history[] = $stored('accounts.user.removed', 'u1', 2);
        self::assertNull(Boundaries::check($boundary, $second[0], $history, [$registered('u2')]), 'a removal frees the address');
        $refusal = Boundaries::refuse('register-user', $boundary, 'at-most-one-user');
        self::assertSame('INVARIANT_VIOLATION', $refusal->errorCode());
    }

    public function test0006EndsWhenRetiresReArmsATimerAndKeepsAnIfThenElseEmitHonest(): void
    {
        $files = Fixtures::files('library', 'pg');
        $class = Fixtures::load($files['src/Process/LoanWatchProcess.php'], 'FeelFormsTest\\Library', 'LoanWatchProcess');
        $manager = new $class();
        $later = static fn (int $days): string => (new \DateTimeImmutable('2030-01-01T00:00:00Z'))->modify('+' . $days . ' days')->format('Y-m-d\TH:i:s\Z');
        $on = static fn (array $instance, string $type, array $data, int $day, string $id): array => ProcessRunner::step($manager, $instance, 'event:' . $type, $data, new \DateTimeImmutable($later($day)), $id);
        $fresh = static fn (string $key): array => ['key' => $key, 'state' => $manager->initialState($key), 'timers' => [], 'outbox' => [], 'position' => 0, 'retired' => false, 'retiredAt' => null];

        $opened = $on($fresh('L1'), 'circulation/loan/loan-opened', ['id' => 'L1', 'copyId' => 'c', 'readerId' => 'r', 'remindAt' => $later(1), 'dueAt' => $later(4), 'email' => 'e', 'title' => 't'], 0, '1');
        $renewed = $on($opened, 'circulation/loan/loan-renewed', ['id' => 'L1', 'remindAt' => $later(2), 'dueAt' => $later(8)], 1, '2');
        self::assertSame(substr($later(1), 0, 10), substr((string) $opened['timers']['remind']['due'], 0, 10));
        self::assertSame(substr($later(2), 0, 10), substr((string) $renewed['timers']['remind']['due'], 0, 10), 'the renewal re-arms the reminder at its new time');
        self::assertNotSame($opened['timers']['remind']['armingId'], $renewed['timers']['remind']['armingId']);
        $returned = $on($renewed, 'circulation/loan/loan-returned', ['id' => 'L1', 'returnedOn' => substr($later(2), 0, 10)], 2, '3');
        self::assertTrue($returned['retired'], 'the returned loan retires through endsWhen');
        self::assertSame([], $returned['timers'], 'retirement cancels the timers');
        self::assertSame([['shelve-copy', null]], self::commands($returned), 'an unreserved loan is shelved (the else branch)');
        self::assertSame('library.copy.shelve-copy', $returned['outbox'][0]['type'] ?? null, 'an outbox entry carries its command type');

        $held = $on($on($fresh('L2'), 'circulation/loan/loan-opened', ['id' => 'L2', 'copyId' => 'c2', 'readerId' => 'r2', 'remindAt' => $later(1), 'dueAt' => $later(4), 'email' => 'e2', 'title' => 't2'], 0, '4'), 'circulation/loan/hold-placed', ['id' => 'L2', 'heldFor' => 'reader-9'], 1, '5');
        $heldBack = $on($held, 'circulation/loan/loan-returned', ['id' => 'L2', 'returnedOn' => substr($later(2), 0, 10)], 2, '6');
        self::assertSame([['hold-copy', 'reader-9']], self::commands($heldBack), 'a reserved loan goes to the hold shelf with its reader (the then branch)');
    }

    public function test0001AdmitGuardWithArithmeticIfThenElseAndCountCompilesAndRuns(): void
    {
        $files = Fixtures::files('manufacturing', 'pg');
        self::loadShared($files);
        Fixtures::load($files['src/Quoting/Domain/Event/QuoteEvents.php'], 'App\\Quoting\\Domain\\Event', 'QuoteEvents');
        foreach (['AcceptQuote', 'DraftQuote', 'PriceQuote', 'RejectQuote', 'SendQuote'] as $command) {
            Fixtures::load($files['src/Quoting/Domain/Command/' . $command . '.php'], 'App\\Quoting\\Domain\\Command', $command);
        }
        $stateClass = Fixtures::load($files['src/Quoting/Domain/QuoteState.php'], 'FeelFormsTest\\Manufacturing', 'QuoteState');
        $quote = Fixtures::load($files['src/Quoting/Domain/Quote.php'], 'FeelFormsTest\\Manufacturing', 'Quote');
        $state = static function (string $validUntil, array $tags, int $quantity, float $amount) use ($stateClass): object {
            $state = new $stateClass('q1');
            $state->status = 'sent';
            $state->validUntil = $validUntil;
            $state->tags = $tags;
            $state->quantity = $quantity;
            $state->amount = $amount;

            return $state;
        };
        $accept = new \App\Quoting\Domain\Command\AcceptQuote('q1');

        self::assertCount(1, $quote::decideAcceptQuote($state('2999-01-01', ['rush'], 2, 3000), $accept, '2030-01-01'), 'amount * quantity >= 5000 on the then branch');
        foreach ([
            'expired' => $state('2029-12-31', ['rush'], 2, 3000),
            'untagged' => $state('2999-01-01', [], 2, 3000),
            'then branch short' => $state('2999-01-01', ['rush'], 2, 2000),
            'else branch short' => $state('2999-01-01', ['rush'], 1, 6000),
        ] as $case => $refused) {
            try {
                $quote::decideAcceptQuote($refused, $accept, '2030-01-01');
                self::fail($case . ' is admitted');
            } catch (\App\Shared\GuardViolation) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** @param array<string, string> $files */
    private static function loadShared(array $files): void
    {
        foreach (['DomainViolation', 'GuardViolation', 'IllegalTransition', 'InvariantViolation'] as $class) {
            if (isset($files['src/Shared/' . $class . '.php']) && !class_exists('App\\Shared\\' . $class, false)) {
                Fixtures::load($files['src/Shared/' . $class . '.php'], 'App\\Shared', $class);
            }
        }
    }

    /**
     * @param array<string, mixed> $instance
     * @return list<array{0: string, 1: mixed}>
     */
    private static function commands(array $instance): array
    {
        return array_map(static fn (array $c): array => [$c['command'], $c['payload']['heldFor'] ?? null], $instance['outbox']);
    }
}
