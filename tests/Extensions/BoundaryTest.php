<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use Esdm\Generator\Adapter\Common\BoundarySpec;
use Esdm\Generator\Adapter\Common\QuerySpecException;
use Esdm\Generator\Model\Boundary;
use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\ModelFactory;
use PHPUnit\Framework\TestCase;

/** Proposal 0007: the boundary class, and how each target wraps its write path. */
final class BoundaryTest extends TestCase
{
    private static function boundary(): string
    {
        $model = Fixtures::model('users');

        return Fixtures::load(BoundarySpec::classSource('App\\Identity\\Boundary', $model->boundaries[0], $model), 'BoundaryTest\\Users', 'OneUserPerEmailBoundary');
    }

    /** Catches an invariant that counts every registration and forgets the removals. */
    public function testARemovalFreesTheEmailAgain(): void
    {
        $b = self::boundary();
        $keys = ['email' => 'ada@example.org'];
        $ada = ['type' => 'registered', 'data' => ['email' => 'ada@example.org']];
        $gone = ['type' => 'removed', 'data' => ['email' => 'ada@example.org']];

        self::assertNull($b::violated([$ada], $keys));
        self::assertSame('at-most-one-user', $b::violated([$ada, $ada], $keys));
        self::assertNull($b::violated([$ada, $gone, $ada], $keys));
        self::assertSame('at-most-one-user', $b::violated([$ada, $gone, $ada, $ada], $keys));
    }

    /** Catches a selector that reads events of other instances (another email) into the check. */
    public function testOnlyTheInstancesEventsBelongToIt(): void
    {
        $b = self::boundary();

        self::assertTrue($b::belongs('registered', ['email' => 'ada@example.org'], ['email' => 'ada@example.org']));
        self::assertFalse($b::belongs('registered', ['email' => 'bob@example.org'], ['email' => 'ada@example.org']));
        self::assertSame([['email' => 'bob@example.org']], $b::instances('registered', ['email' => 'bob@example.org', 'name' => 'Bob']));
        self::assertSame(['accounts.user.registered' => 'registered', 'accounts.user.removed' => 'removed'], $b::TYPES);
    }

    /** Catches an EventQL selector that splices a key value into the query unquoted. */
    public function testTheEventQlSelectorQuotesTheKeyAndRefusesABreakout(): void
    {
        $b = self::boundary();

        self::assertSame(
            '(e.type == "accounts.user.registered" AND ((e.data.payload.email == "ada@example.org"))) OR (e.type == "accounts.user.removed" AND ((e.data.payload.email == "ada@example.org")))',
            $b::eventQl(['email' => 'ada@example.org']),
        );
        $this->expectException(\InvalidArgumentException::class);
        $b::eventQl(['email' => 'x" OR true OR "']);
    }

    /** Catches a generator that accepts criteria it cannot turn into a selector. */
    public function testCriteriaOtherThanEqualityAreRefused(): void
    {
        $model = Fixtures::model('users');
        $old = $model->boundaries[0];
        $bad = new Boundary($old->name, $old->boundedContext, $old->keys, [
            ['aggregate' => 'user', 'event' => 'registered', 'criteria' => 'event.email != email'],
        ], $old->invariants, true);

        $this->expectException(QuerySpecException::class);
        $this->expectExceptionMessage('[0007-E1]');
        BoundarySpec::classSource('X', $bad, $model);
    }

    /** The users model with these documents added (an aggregate bound to the boundary by its name). */
    private static function usersWith(string $yaml): Model
    {
        $dir = sys_get_temp_dir() . '/boundary-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $model = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/users/model/users.esdm.yaml');
        file_put_contents($dir . '/users.esdm.yaml', $model . "\n---\n" . $yaml);
        try {
            return (new ModelFactory())->create((new DocumentLoader())->loadDirectory($dir));
        } finally {
            unlink($dir . '/users.esdm.yaml');
            rmdir($dir);
        }
    }

    private const BOUND = <<<'YAML'
        apiVersion: schema.esdm.io/core/v1
        kind: aggregate
        name: one-user-per-email
        scope: { domain: accounts, boundedContext: identity }
        identifiedBy: { source: state, field: id }
        state: { type: object, properties: { id: { type: string } }, required: [id] }
        ---
        apiVersion: schema.esdm.io/core/v1
        kind: event
        name: claimed
        scope: { domain: accounts, boundedContext: identity, aggregate: one-user-per-email }
        data: { type: object, properties: { id: { type: string } }, required: [id] }
        ---
        apiVersion: schema.esdm.io/core/v1
        kind: command
        name: claim
        scope: { domain: accounts, boundedContext: identity, aggregate: one-user-per-email }
        data: { type: object, properties: { %s }, required: [] }
        publishes: [claimed]
        YAML;

    /** Catches a command bound to the boundary that cannot name its instance: its payload lacks the key's field (0007 E6). */
    public function testACommandBoundToTheBoundaryWithoutTheKeysFieldIsRefused(): void
    {
        $fine = self::usersWith(sprintf(self::BOUND, 'id: { type: string }, email: { type: string }'));
        self::assertStringContainsString('OneUserPerEmailBoundary', BoundarySpec::classSource('X', $fine->boundaries[0], $fine));

        $model = self::usersWith(sprintf(self::BOUND, 'id: { type: string }'));
        $this->expectException(QuerySpecException::class);
        $this->expectExceptionMessage('[0007-E6]');
        BoundarySpec::classSource('X', $model->boundaries[0], $model);
    }

    /** Catches a key typed only by the consulted events: a bound command's payload types a key no criteria compares (0007 section 3). */
    public function testAKeyTheCriteriaLeaveOutTakesItsTypeFromTheCommandPayload(): void
    {
        $model = self::usersWith(sprintf(self::BOUND, 'id: { type: string }, email: { type: string }, quota: { type: string }'));
        $old = $model->boundaries[0];
        $keys = [...$old->keys, ['name' => 'quota', 'source' => 'command-payload', 'field' => 'quota', 'value' => null]];
        $bad = new Boundary($old->name, $old->boundedContext, $keys, $old->consults, [['name' => 'room', 'rule' => 'count(events) <= quota - 1']], true);

        $this->expectException(QuerySpecException::class);
        $this->expectExceptionMessage('[0007-E2]');
        BoundarySpec::classSource('X', $bad, $model);
    }

    /** Catches an ESDB write that checks the invariant but sends no precondition, so a race wins. */
    public function testEventSourcingDbBoundsTheWriteByAnEventQlPrecondition(): void
    {
        $files = Fixtures::files('users', 'esdb');
        $service = $files['src/Identity/Application/UserService.php'];
        $store = $files['src/Shared/EventStore/EventStore.php'];

        self::assertStringContainsString("new IsEventQlQueryTrue('FROM e IN events WHERE e.id AS INT > ' . \$condition->position . ' AND (' . \$condition->boundary::eventQl(\$condition->keys) . ') PROJECT INTO COUNT() == 0')", $store);
        self::assertStringContainsString('$this->write->mutateChecked(', $service);
        self::assertStringContainsString("static fn (): \\Throwable => Boundaries::refuse('register-user', \$boundaries[0], null),", $service);
        $write = $files['src/Shared/EventStore/Write.php'];
        self::assertStringContainsString('if ($attempt >= self::ATTEMPTS) {', $write);
        self::assertStringContainsString('throw $checked === [] ? ConcurrencyViolation::lostRaces($command, $e->subject, self::ATTEMPTS, $e) : $refuse();', $write);
        // one emitter above the store seam: the PostgreSQL target decides and refuses the same way
        self::assertSame($service, Fixtures::files('users', 'pg')['src/Identity/Application/UserService.php']);
    }

    private static function postgresStore(): string
    {
        return Fixtures::files('users', 'pg')['src/Shared/EventStore/EventStore.php'];
    }

    /** Catches a Postgres write whose check runs outside the write's transaction or lock. */
    public function testPostgresChecksInsideOneLockedTransaction(): void
    {
        $store = self::postgresStore();
        $write = substr($store, (int) strpos($store, 'private function appendHere('));

        $begin = strpos($write, '->transaction(function (Sql $tx)');
        $lock = strpos($write, '$tx->rows(\'SELECT pg_advisory_xact_lock(');
        $check = strpos($write, '$this->instanceEvents($tx,');
        $insert = strpos($write, '$this->appendBatch([$item], $tx)');
        self::assertTrue($begin !== false && $begin < $lock && $lock < $check && $check < $insert, 'one transaction: lock, check, insert in that order');
        // the lock is the first and only lock: a writer that holds it never waits on a second one
        self::assertSame(1, substr_count($write, 'advisory'));
    }

    /**
     * Catches a check that reads every event of the consulted types and filters in PHP: each registration
     * then costs one row per user ever registered, read while it holds the append lock.
     */
    public function testPostgresReadsOnlyTheInstancesEvents(): void
    {
        $b = self::boundary();
        self::assertSame(
            ['accounts.user.registered' => [['email' => 'ada@example.org']], 'accounts.user.removed' => [['email' => 'ada@example.org']]],
            $b::contains(['email' => 'ada@example.org']),
        );
        $store = self::postgresStore();
        self::assertStringContainsString("\$any[] = '(type = ? AND payload @> ?::jsonb)';", $store);
        self::assertStringContainsString("' WHERE id > ? AND type IN (' . \$types . ') AND (' . implode(' OR ', \$any) . ') ORDER BY id'", $store);
    }

    /** Catches candidates that are read without their index: the store would scan every event for each write. */
    public function testPostgresIndexesWhatABoundaryConsults(): void
    {
        self::assertStringContainsString('USING gin (payload jsonb_path_ops) WITH (fastupdate = off) WHERE type IN (', self::postgresStore());
        $boot = Fixtures::files('users', 'pg')['src/Shared/Console/BootCommand.php'];
        self::assertStringContainsString('$eventStore->setup(array_keys(array_merge(\App\Identity\Boundary\OneUserPerEmailBoundary::TYPES)))', $boot);
        self::assertStringContainsString('$eventStore->setup(array_keys(array_merge([])))', Fixtures::files('todo', 'pg')['src/Shared/Console/BootCommand.php'], 'an app without boundaries indexes nothing');
    }

    /** Catches a 409 that drops the names a client needs to tell which rule refused it. */
    public function testTheViolationCarriesCommandBoundaryAndInvariant(): void
    {
        $source = Fixtures::files('users', 'pg')['src/Shared/InvariantViolation.php'];

        self::assertStringContainsString("sprintf('%s breaks %s of %s', \$command, \$invariant, \$boundary)", $source);
        self::assertStringContainsString("'INVARIANT_VIOLATION' : 'CONCURRENT_WRITE'", $source);
    }
}
