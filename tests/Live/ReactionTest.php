<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use Esdm\Generator\Tests\Vectors\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;

/** Policies of a generated app and the commands of its reactions, on real stores. */
final class ReactionTest extends ProcessTestCase
{
    private const FINE = <<<'PHP'
    use Kit\Sender;
    $fineCharged = static fn (string $id, string $reader) => append('/fine/' . $id, 'library.fine.fine-charged', ['id' => $id, 'readerId' => $reader, 'loanId' => 'l1', 'amount' => 200]);
    $title = static fn (string $id): array => ['id' => $id, 'title' => 'T', 'authors' => 'A', 'isbn' => 'i', 'year' => 2020, 'subjects' => ['S'], 'genre' => 'g', 'branch' => 'b', 'lat' => 1, 'lng' => 2, 'inventoryNumber' => 'n-' . $id, 'shelfMark' => 's'];
    $cataloged = static fn (string $id) => append('/title/' . $id, 'library.title.title-cataloged', $title($id));
    boot();
    started();

    PHP;

    // blueprint-test: R3-1.reaction-to-a-malformed-id-is-final
    #[DataProvider('targets')]
    public function testAPolicyWhoseTargetIdNoStoreTakesPassesItsEvent(string $target): void
    {
        $got = self::reaction($target, <<<'PHP'
        $fineCharged('e1', 'a.1');
        $pid = feed('policy_block_on_fee_1');
        settled('policy_block_on_fee_1');
        stop($pid);
        $status = status('policy_block_on_fee_1');
        return [count(sent()), $status['state'], $status['attempts'], count(events())];
        PHP);
        self::assertSame([1, 'running', 0, 1], $got);
    }

    // blueprint-test: R4-6.reaction-command-carries-its-own-id
    #[DataProvider('targets')]
    public function testTheCommandOfAReactionCarriesTheIdOfTheReaction(string $target): void
    {
        $got = self::reaction($target, <<<'PHP'
        Sender::$goesOn = false;
        (wired()['policy_stock_first_copy_1']->handle)(storeEvent('library.title.title-cataloged', '/title/t1', $title('t1'), 41));
        base(['outbox' => [CHARGE]]);
        dispatch(new App\Shared\Process\Engine([new App\Process\LoanWatchProcess()], database(), Kit\commands(), static fn () => null, static fn (): int => store()->head()));
        return array_map(static fn (array $c): array => [$c['correlation'], $c['causation']], sent());
        PHP);
        self::assertSame(array_map(static fn (string $id): array => [$id, $id], ['policy_stock_first_copy_1:41:0', 'loan-watch:l1:1:0']), $got);
    }

    // blueprint-test: R3-8.reaction-create-keeps-uuidv5
    #[DataProvider('targets')]
    public function testACreateOfAReactionHandledTwiceMintsOneId(string $target): void
    {
        $got = self::reaction($target, <<<'PHP'
        for ($i = 0; $i < 2; $i++) {
            (wired()['policy_stock_first_copy_1']->handle)(storeEvent('library.title.title-cataloged', '/title/t1', $title('t1'), 41));
        }
        return array_map(static fn (StoredEvent $e): array => [$e->subject, $e->causationId], events('library.copy.copy-added'));
        PHP);
        $minted = array_column(Vectors::load('minted-id-v5')['cases'], null, 'id')['policy']['expect']['value'];
        self::assertSame([['/copy/' . $minted, 'policy_stock_first_copy_1:41:0']], $got);
    }

    // blueprint-test: P1002-6.lost-race-of-a-reaction-is-retried
    #[DataProvider('targets')]
    public function testACommandOfAPolicyThatLosesItsRaceIsSentUntilItGoesThrough(string $target): void
    {
        $got = self::reaction($target, <<<'PHP'
        Sender::$goesOn = false;
        Sender::$first = static function (string $type, array $data, string $causation): void {
            $n = nth($causation);
            if ($n <= 5) {
                throw App\Shared\ConcurrencyViolation::lostRaces('block-reader', '/reader/r1', 3);
            }
            if ($n === 6) {
                throw new App\Shared\InvariantViolation('block-reader', 'b', null);
            }
            note('effect');
        };
        $fineCharged('e1', 'r1');
        $pid = feed('policy_block_on_fee_1');
        settled('policy_block_on_fee_1', 60_000);
        usleep(300_000);
        stop($pid);
        $status = status('policy_block_on_fee_1');
        return [count(sent()), count(array_keys(noted(), 'effect', true)), $status['state'], $status['attempts'], $status['failures'] ?? []];
        PHP);
        self::assertSame([7, 1, 'running', 0, []], $got);
    }

    // blueprint-test: P1002-6.infrastructure-failure-reaches-the-rule
    #[DataProvider('targets')]
    public function testAPolicyWhoseCommandFindsNoStoreRetriesAndIsSentOnceMore(string $target): void
    {
        $got = self::reaction($target, <<<'PHP'
        Sender::$goesOn = false;
        Sender::$first = static function (string $type, array $data, string $causation): void {
            if (nth('send') === 1) {
                throw StoreFailure::unreachable('the store is away');
            }
            $status = status('policy_block_on_fee_1');
            note('shown ' . $status['state'] . ' ' . $status['attempts']);
        };
        $fineCharged('e1', 'r1');
        $pid = feed('policy_block_on_fee_1');
        settled('policy_block_on_fee_1');
        until(static fn (): bool => status('policy_block_on_fee_1')['state'] === 'running');
        stop($pid);
        return [array_values(array_filter(noted(), static fn (string $l): bool => str_starts_with($l, 'shown'))), count(sent())];
        PHP);
        self::assertSame([['shown retrying 0'], 2], $got);
    }

    /** The first command of a lane waits until the test lets it go; the others say when they are done. */
    private const HELD = <<<'PHP'
    Sender::$goesOn = false;
    $hold = static function (string $field, string $held): void {
        Sender::$first = static function (string $type, array $data) use ($field, $held): void {
            note('begun ' . $data[$field]);
            if ($data[$field] === $held && nth('first') === 1) {
                until(static fn (): bool => is_file(Kit\notes() . '.go'));
            }
            note('done ' . $data[$field]);
        };
    };
    $of = static fn (string $what): array => array_values(array_map(static fn (string $l): string => substr($l, strlen($what) + 1), array_filter(noted(), static fn (string $l): bool => str_starts_with($l, $what . ' '))));
    $seen = static function (string $free, string $subscription) use ($of): array {
        $pid = feed($subscription);
        until(static fn (): bool => in_array($free, $of('done'), true));
        usleep(200_000);
        $begun = $of('begun');
        sort($begun);
        $before = [$begun, $of('done')];
        touch(Kit\notes() . '.go');
        until(static fn (): bool => count($of('done')) === 3);
        stop($pid);

        return [...$before, $of('done')];
    };

    PHP;

    // blueprint-test: P1002-9.policy-lane-is-the-target
    #[DataProvider('targets')]
    public function testTheCommandsOfAPolicyForOneTargetGoOutInOrder(string $target): void
    {
        $got = self::reaction($target, self::HELD . <<<'PHP'
        $hold('id', 'r1');
        foreach (['f1' => 'r1', 'f2' => 'r1', 'f3' => 'r2'] as $fine => $reader) {
            $fineCharged($fine, $reader);
        }
        return $seen('r2', 'policy_block_on_fee_1');
        PHP);
        self::assertSame([['r1', 'r2'], ['r2'], ['r2', 'r1', 'r1']], $got);
    }

    // blueprint-test: P1002-9.minting-policy-lane-is-the-source
    #[DataProvider('targets')]
    public function testAPolicyWhoseCommandCreatesKeepsTheOrderOfItsSource(string $target): void
    {
        $got = self::reaction($target, self::HELD . <<<'PHP'
        $hold('titleId', 't1');
        array_map($cataloged, ['t1', 't1', 't2']);
        return $seen('t2', 'policy_stock_first_copy_1');
        PHP);
        self::assertSame([['t1', 't2'], ['t2'], ['t2', 't1', 't1']], $got);
    }

    // blueprint-test: S3-reaction.events-store-their-causation
    #[DataProvider('targets')]
    public function testTheEventsOfAPolicyAndAProcessManagerStoreTheirCausation(string $target): void
    {
        [$source, $copies, $fines] = self::reaction($target, <<<'PHP'
        $cataloged('t1');
        $source = events()[0]->id;
        $pid = feed('policy_stock_first_copy_1');
        settled('policy_stock_first_copy_1');
        stop($pid);
        base(['outbox' => [CHARGE]]);
        dispatch(new App\Shared\Process\Engine([new App\Process\LoanWatchProcess()], database(), Kit\commands(), static fn () => null, static fn (): int => store()->head()));
        $causes = static fn (string $type): array => array_map(static fn (StoredEvent $e): string => $e->causationId, events($type));
        return [$source, $causes('library.copy.copy-added'), $causes('library.fine.fine-charged')];
        PHP);
        self::assertSame([['policy_stock_first_copy_1:' . $source . ':0'], ['loan-watch:l1:1:0']], [$copies, $fines]);
    }

    // blueprint-test: S3-reaction.repeated-reaction-has-one-effect
    #[DataProvider('targets')]
    public function testAReactionHandledAgainHasOneEffect(string $target): void
    {
        $got = self::reaction($target, <<<'PHP'
        $handle = static fn (string $id, StoredEvent $event) => (wired()[$id]->handle)($event);
        $cataloged('t1');
        $source = events()[0];
        $pids = array_map(static function (int $n) use ($handle, $source): int {
            $pid = Kit\fork();
            if ($pid === 0) {
                try {
                    $handle('policy_stock_first_copy_1', $source);
                } catch (Throwable $e) {
                    note('lost ' . $e->getMessage());
                }
                posix_kill(posix_getpid(), SIGKILL);
            }

            return $pid;
        }, [1, 2]);
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $handle('policy_stock_first_copy_1', $source);
        append('/reader/r1', 'library.reader.reader-registered', ['id' => 'r1', 'name' => 'R', 'email' => 'r@x']);
        append('/reader/r1', 'library.reader.card-issued', ['id' => 'r1', 'cardNumber' => 'c', 'validUntil' => '2027-01-01']);
        $fineCharged('f1', 'r1');
        [$fine] = events('library.fine.fine-charged');
        $handle('policy_block_on_fee_1', $fine);
        $unblocked = post('/members/unblock-reader', ['id' => 'r1'])['status'];
        $handle('policy_block_on_fee_1', $fine);
        $reader = array_values(array_filter(events(), static fn (StoredEvent $e): bool => $e->subject === '/reader/r1'));
        return [
            array_map(static fn (StoredEvent $e): string => $e->subject, events('library.copy.copy-added')) === ['/copy/' . App\Shared\Subscription\Causation::mintedId('policy_stock_first_copy_1:' . $source->id . ':0')],
            $unblocked,
            array_map(static fn (StoredEvent $e): string => $e->causationId, events('library.reader.reader-blocked')) === ['policy_block_on_fee_1:' . $fine->id . ':0'],
            end($reader)->type,
        ];
        PHP);
        self::assertSame([true, 200, true, 'library.reader.reader-unblocked'], $got);
    }

    private static function reaction(string $target, string $body): mixed
    {
        return self::process($target, self::FINE . $body);
    }
}
