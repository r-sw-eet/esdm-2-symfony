<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The rule "one user per e-mail" across all users, on the real event stores. */
final class BoundaryTest extends LiveTestCase
{
    private const EXAMPLE = '0007-dynamic-consistency-boundary';

    private const USER = <<<'PHP'
    use App\Shared\ConcurrencyViolation;
    use App\Shared\EventStore\BoundaryCondition;
    use App\Shared\EventStore\DomainEvent;
    boot();
    started();
    $register = static function (string $email): array {
        $answer = post('/identity/register-user', ['email' => $email, 'name' => 'N']);

        return [$answer['status'], $answer['body']];
    };
    /** Registers a user beside the app; what it returns removes the user again. */
    $rival = static function (string $email): Closure {
        $id = 'r' . bin2hex(random_bytes(4));
        append('/user/' . $id, 'accounts.user.registered', ['id' => $id, 'email' => $email, 'name' => 'R', 'status' => 'active']);

        return static fn () => append('/user/' . $id, 'accounts.user.removed', ['id' => $id, 'email' => $email, 'status' => 'removed']);
    };
    $registered = static fn (): array => events('accounts.user.registered');

    PHP;

    // blueprint-test: S3-boundary.guard-reads-only-its-instance
    #[DataProvider('targets')]
    public function testTheGuardOfAnAppendSeesLaterEventsOfItsOwnInstanceOnly(string $target): void
    {
        self::assertSame([[9, 'lost race'], [10, 'stored'], 'stored', 'stored'], self::inApp($target, self::USER . <<<'PHP'
        while (store()->head() < 8) {
            append('/none/0', 'test.row.none');
        }
        $rival('old@x');
        $guarded = static function (string $email, Closure $before): array {
            $at = store()->head();
            $id = 'g' . bin2hex(random_bytes(4));
            $condition = new BoundaryCondition(array_map(static fn (string $type): array => ['type' => 'accounts.user.' . $type, 'data' => ['email' => $email]], ['registered', 'removed']), $at, 'one-user-per-email');
            $before();
            try {
                store()->append('/user/' . $id, [new DomainEvent('accounts.user.registered', ['id' => $id, 'email' => $email, 'name' => 'G', 'status' => 'active'])], 'c', condition: $condition);
            } catch (ConcurrencyViolation) {
                return [$at, 'lost race'];
            }
            return [$at, 'stored'];
        };
        return [
            $guarded('a@x', static fn () => $rival('a@x')),
            $guarded('old@x', static fn () => null),
            $guarded('a1@x', static fn () => $rival('b@x'))[1],
            $guarded('a2@x', static fn () => append('/row/1', 'test.row.a', ['email' => 'a2@x']))[1],
        ];
        PHP, example: self::EXAMPLE));
    }

    // blueprint-test: S3-boundary.changed-boundary-is-read-again
    #[DataProvider('targets')]
    public function testABoundaryThatChangedAndStillHoldsLetsTheCommandThrough(string $target): void
    {
        self::assertSame([200, 2, 1], self::withRival($target, <<<'PHP'
        $tries = 0;
        $GLOBALS['rival'] = static function () use (&$tries, $rival): void {
            if (++$tries === 1) {
                $rival('a@x')();
            }
        };
        [$status, $body] = $register('a@x');
        return [$status, $tries, count(array_filter($registered(), static fn ($e): bool => $e->subject === '/user/' . ($body['id'] ?? '')))];
        PHP));
    }

    // blueprint-test: R10-11.sixteen-lost-races-name-the-boundary
    #[DataProvider('targets')]
    public function testSixteenLostRacesNameTheBoundary(string $target): void
    {
        self::assertSame([409, [
            'error' => 'CONFLICT',
            'message' => 'register-user lost 16 concurrent writes on one-user-per-email',
            'details' => ['errorCode' => 'CONCURRENT_WRITE', 'command' => 'register-user', 'boundary' => 'one-user-per-email'],
        ], 16, 0], self::withRival($target, <<<'PHP'
        $tries = 0;
        $GLOBALS['rival'] = static function () use (&$tries, $rival): void {
            $tries++;
            $rival('a@x')();
        };
        return [...$register('a@x'), $tries, count(array_filter($registered(), static fn ($e): bool => !str_starts_with($e->subject, '/user/r')))];
        PHP));
    }

    // blueprint-test: R10-15.every-character-of-a-key-is-data
    #[DataProvider('targets')]
    public function testEveryCharacterOfAKeyIsData(string $target): void
    {
        $keys = [
            'a" || true || "@x', 'a\\@x', 'a\\"@x', 'a\\\\"@x', "a'@x", "a\n@x", "a\r@x", "a\t@x", "a\u{1}@x", "a\u{8}\u{c}@x",
            'a\n@x', 'aA@x', 'a\u0041@x', 'a${x}%_@x', "\u{fc}@x", "u\u{308}@x", "\u{1f600}@x", "a\u{2028}@x",
        ];
        $got = self::inApp($target, self::USER . <<<'PHP'
        $seen = [$register('first@x')[0] => true];
        foreach ($input as $email) {
            $seen[$register($email)[0] . ' ' . ($register($email)[1]['details']['errorCode'] ?? '')] = true;
        }
        return [array_keys($seen), array_map(static fn ($e): string => $e->payload['email'], $registered())];
        PHP, $keys, self::EXAMPLE);
        self::assertSame([[200, '200 INVARIANT_VIOLATION'], ['first@x', ...$keys]], $got);
    }

    /** `$GLOBALS['rival']` runs between the check of the boundary and the append. */
    private static function withRival(string $target, string $body): mixed
    {
        $path = 'src/Shared/EventStore/Write.php';
        $at = "            \$condition = \$guard(\$events);\n";
        $text = App::files(self::EXAMPLE, $target)[$path];
        self::assertStringContainsString($at, $text);

        return self::inApp($target, self::USER . $body, example: self::EXAMPLE, files: [$path => str_replace($at, $at . "            (\$GLOBALS['rival'])();\n", $text)]);
    }
}
