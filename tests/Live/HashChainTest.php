<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\TestWith;

/** The hash chain of the PostgreSQL event store and `ops verify`, on a real PostgreSQL. */
final class HashChainTest extends LiveTestCase
{
    /** Eight events through the app; each check starts from them. */
    private const EIGHT = <<<'PHP'
    boot();
    for ($n = 1; $n <= 8; $n++) {
        store()->append('/loan/l' . $n, [new App\Shared\EventStore\DomainEvent('library.loan.hold-placed', ['id' => 'l' . $n, 'heldFor' => 'r' . $n])], 'corr-' . $n, null, null, null, 'cause-' . $n);
    }
    change('CREATE TABLE kept AS SELECT * FROM eventstore');
    $verified = static function (string $statements = ''): array {
        change('ALTER TABLE eventstore DISABLE TRIGGER USER; DELETE FROM eventstore; INSERT INTO eventstore SELECT * FROM kept; ALTER TABLE eventstore ENABLE TRIGGER USER;' . $statements);
        $got = ops('verify');

        return [$got['code'], $got['answer']];
    };

    PHP;

    private static function report(?string $brokenAt, int $checked, int $unchecked = 0): array
    {
        return [$brokenAt === null ? 0 : 1, ['intact' => $brokenAt === null, 'brokenAt' => $brokenAt, 'checked' => $checked, 'unchecked' => $unchecked]];
    }

    // blueprint-test: R7-14.intact-chain-verifies
    public function testAnUntouchedStoreVerifies(): void
    {
        self::assertSame([self::report(null, 8), true, self::report(null, 0)], self::chain(<<<'PHP'
        $full = $verified();
        $rows = sql('SELECT predecessor_hash, hash, hash_version FROM eventstore ORDER BY id');
        $linked = true;
        foreach ($rows as $i => $row) {
            $linked = $linked && $row['predecessor_hash'] === ($i === 0 ? str_repeat('0', 64) : $rows[$i - 1]['hash']) && preg_match('/^[0-9a-f]{64}$/', $row['hash']) === 1 && $row['hash_version'] === 1;
        }
        change('DELETE FROM eventstore');
        $none = ops('verify');
        return [$full, $linked, [$none['code'], $none['answer']]];
        PHP));
    }

    // blueprint-test: R7-14.changed-field-names-its-event
    public function testAChangeOfAnyFieldNamesItsEvent(): void
    {
        $changes = [
            "subject = '/loan/other'", "type = 'library.loan.loan-opened'", "source = 'https://other'", 'correlation_id = NULL', 'causation_id = NULL',
            "payload = '{\"id\": \"l4\", \"heldFor\": \"other\"}'", "time = time + interval '1 microsecond'", "hash = repeat('a', 64)", "predecessor_hash = repeat('a', 64)",
        ];
        self::assertSame(array_fill_keys($changes, self::report('4', 8)), self::chain(<<<'PHP'
        return array_map(static fn (string $change): array => $verified('UPDATE eventstore SET ' . $change . ' WHERE id = 4'), array_combine($input, $input));
        PHP, $changes));
    }

    // blueprint-test: R7-14.removed-row-names-the-next
    public function testARemovedRowNamesTheNextOne(): void
    {
        self::assertSame([self::report('5', 7), self::report('2', 7)], self::chain(<<<'PHP'
        return [$verified('DELETE FROM eventstore WHERE id = 4'), $verified('DELETE FROM eventstore WHERE id = 1')];
        PHP));
    }

    // blueprint-test: R7-14.swapped-rows-name-the-lower-id
    public function testTwoSwappedRowsNameTheLowerId(): void
    {
        [$code, $report] = self::chain(<<<'PHP'
        return $verified('UPDATE eventstore SET id = -id WHERE id IN (4, 5); UPDATE eventstore SET id = 9 + id WHERE id < 0');
        PHP);
        self::assertSame([1, false, '4'], [$code, $report['intact'], $report['brokenAt']]);
    }

    // blueprint-test: R7-14.reset-version-names-its-row
    public function testAResetVersionNamesItsRow(): void
    {
        self::assertSame([self::report('4', 8), self::report('4', 8)], self::chain(<<<'PHP'
        return [$verified('UPDATE eventstore SET hash_version = NULL WHERE id = 4'), $verified('UPDATE eventstore SET hash_version = 2 WHERE id = 4')];
        PHP));
    }

    // blueprint-test: R7-14.limits-are-as-stated
    public function testACutEndAndAResetBeginningDoNotShow(): void
    {
        self::assertSame([self::report(null, 7), self::report(null, 5, 3)], self::chain(<<<'PHP'
        return [$verified('DELETE FROM eventstore WHERE id = 8'), $verified('UPDATE eventstore SET hash_version = NULL WHERE id <= 3')];
        PHP));
    }

    // blueprint-test: R7-14.refused-append-leaves-the-chain-intact
    public function testARefusedAppendLeavesTheChainIntact(): void
    {
        self::assertSame(['SubjectNotPristine', 8, true, self::report(null, 9)], self::chain(<<<'PHP'
        $add = static fn (string $precondition) => store()->append('/loan/l1', [new App\Shared\EventStore\DomainEvent('library.loan.hold-placed', ['id' => 'l1'])], 'c', $precondition);
        $refused = (new ReflectionClass(judge(static fn () => $add('pristine'))[2]))->getShortName();
        $after = sql('SELECT count(*) AS n FROM eventstore')[0]['n'];
        change("SELECT nextval(pg_get_serial_sequence('eventstore', 'id'))");
        $add('populated');
        $got = ops('verify');
        return [$refused, $after, sql('SELECT max(id) AS n FROM eventstore')[0]['n'] > 9, [$got['code'], $got['answer']]];
        PHP));
    }

    // blueprint-test: R7-14.parallel-appends-stay-intact
    public function testAppendsOfSixteenProcessesKeepOneChain(): void
    {
        self::assertSame([array_fill(0, 16, 5), self::report(null, 320)], self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        store()->close();
        $writer = static fn (int $w): Closure => static function () use ($w): int {
            $refused = 0;
            for ($n = 1; $n <= 25; $n++) {
                try {
                    store()->append($n % 5 === 0 ? '/loan/none' . $w : '/loan/w' . $w, [new App\Shared\EventStore\DomainEvent('library.loan.hold-placed', ['n' => $n])], 'c', $n % 5 === 0 ? 'populated' : null);
                } catch (App\Shared\ConcurrencyViolation) {
                    $refused++;
                }
            }

            return $refused;
        };
        $refused = together(array_map($writer, range(0, 15)));
        $got = ops('verify');
        return [$refused, [$got['code'], $got['answer']]];
        PHP));
    }

    /** The event table of the release before: no version, and ids of a reaction as empty texts. */
    private const OLDER = <<<'SQL'
        CREATE TABLE eventstore (id BIGSERIAL PRIMARY KEY, source TEXT NOT NULL, subject TEXT NOT NULL, type TEXT NOT NULL, payload JSONB NOT NULL,
            correlation_id TEXT NOT NULL DEFAULT '', causation_id TEXT NOT NULL DEFAULT '', time TIMESTAMPTZ NOT NULL DEFAULT now());
        INSERT INTO eventstore (source, subject, type, payload) SELECT 's', '/loan/l' || n, 'library.loan.hold-placed', '{}' FROM generate_series(1, 3) n;
        SQL;
    private const HASHES = <<<'SQL'
        ALTER TABLE eventstore ADD COLUMN predecessor_hash TEXT NOT NULL DEFAULT '', ADD COLUMN hash TEXT NOT NULL DEFAULT '';
        UPDATE eventstore SET hash = md5(id::text), predecessor_hash = md5((id - 1)::text);
        SQL;

    // blueprint-test: R7-14.older-store-boots-appends-and-verifies
    #[TestWith(['', null, '0000000000000000000000000000000000000000000000000000000000000000'])]
    #[TestWith([self::HASHES, 'eccbc87e4b5ce2fe28308fd9f2a7baf3', 'eccbc87e4b5ce2fe28308fd9f2a7baf3'])]
    public function testAnOlderStoreBootsAppendsAndVerifies(string $hashes, ?string $third, string $link): void
    {
        self::assertSame([self::report(null, 2, 3), true, [null, null, null, 1, 1], $third, $link], self::inApp(App::POSTGRES, <<<'PHP'
        change($input);
        $old = static fn (): array => array_map(static function (array $row): array {
            $row = json_decode($row['row'], true) + ['hash_version' => null, 'hash' => null, 'predecessor_hash' => null];
            ksort($row);

            return $row;
        }, sql('SELECT to_jsonb(e) AS row FROM eventstore e WHERE id <= 3 ORDER BY id'));
        $before = $old();
        boot();
        append('/loan/l4', 'library.loan.hold-placed');
        append('/loan/l5', 'library.loan.hold-placed');
        boot();
        $got = ops('verify');
        $rows = sql('SELECT predecessor_hash, hash, hash_version FROM eventstore ORDER BY id');
        return [[$got['code'], $got['answer']], $old() === $before, array_column($rows, 'hash_version'), $rows[2]['hash'], $rows[3]['predecessor_hash']];
        PHP, self::OLDER . $hashes));
    }

    // blueprint-test: R7-14.verify-without-a-store-exits-3
    public function testOpsVerifyWithoutAStoreExits3(): void
    {
        self::assertSame([[3, 'STORE_UNAVAILABLE'], [3, 'STORE_UNAVAILABLE'], true], self::inApp(App::POSTGRES, <<<'PHP'
        boot();
        $url = static fn (string $at): string => preg_replace('#@[^/]+/#', '@' . $at . '/', getenv('DATABASE_URL'));
        $seen = static function (): array {
            $got = ops('verify');

            return [$got['code'], $got['answer']['error'] ?? null];
        };
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        [$closed, $open] = [$url('127.0.0.1:' . freePort()), $url(stream_socket_get_name($silent, false))];
        env('DATABASE_URL', $closed);
        $refused = $seen();
        env('DATABASE_URL', $open);
        $from = microtime(true);
        return [$refused, $seen(), microtime(true) - $from < 15];
        PHP));
    }

    // blueprint-test: R7-14.verify-is-a-usage-error-on-eventsourcingdb
    public function testOpsVerifyIsAUsageErrorOnEventSourcingDb(): void
    {
        $got = self::inApp(App::ESDB, <<<'PHP'
        return ops('verify');
        PHP);
        self::assertSame([64, ''], [$got['code'], $got['output']]);
        self::assertStringContainsString('retry-instance', $got['errors']);
        self::assertStringNotContainsString('verify', $got['errors']);
    }

    private static function chain(string $body, mixed $input = null): mixed
    {
        return self::inApp(App::POSTGRES, self::EIGHT . $body, $input);
    }
}
