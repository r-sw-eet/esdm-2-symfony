<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Adapter\SymfonyEventSourcingDb\SymfonyEventSourcingDbAdapter;
use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\ModelFactory;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;
use Thenativeweb\Eventsourcingdb\Client;
use Thenativeweb\Eventsourcingdb\CloudEvent;

/**
 * symfony-eventsourcingdb: a mutate on a well-formed id without events answers like the family,
 * 409 ILLEGAL_TRANSITION "<cmd> is not allowed while "undefined"", on the plain and the boundary
 * path, with or without a state machine. The emitted services run against a stand-in store.
 */
final class UnknownSubjectTest extends TestCase
{
    private const UNKNOWN = '00000000-0000-0000-0000-000000000000';
    private const SHARED = [
        'src/Shared/DomainViolation.php', 'src/Shared/IllegalTransition.php', 'src/Shared/GuardViolation.php',
        'src/Shared/ConcurrencyViolation.php', 'src/Shared/InvariantViolation.php', 'src/Shared/Boundary/Boundaries.php', 'src/Shared/EventStore/Write.php', 'src/Shared/MalformedSubject.php', 'src/Shared/SubjectNotPristine.php',
        'src/Shared/EventStore/DomainEvent.php', 'src/Shared/EventStore/EventTypes.php', 'src/Shared/EventStore/SchemaMismatch.php', 'src/Shared/EventStore/EventSchema.php', 'src/Shared/EventStore/StoredEvent.php', 'src/Shared/EventStore/UndecodableEvent.php', 'src/Shared/EventStore/BoundaryCondition.php', 'src/Shared/EventStore/StoreConnection.php', 'src/Shared/Subscription/TransientFailure.php', 'src/Shared/Subscription/Failure.php', 'src/Shared/EventStore/EventStore.php',
    ];
    private const DIRECTORY = [
        'src/Listing/Domain/Event/CompanyEvents.php', 'src/Listing/Domain/CompanyState.php', 'src/Listing/Domain/Company.php',
        'src/Listing/Domain/Command/ListCompany.php', 'src/Listing/Domain/Command/RenameCompany.php', 'src/Listing/Application/CompanyService.php',
    ];
    private const USERS = [
        'src/Identity/Domain/Event/UserEvents.php', 'src/Identity/Domain/UserState.php', 'src/Identity/Domain/User.php',
        'src/Identity/Domain/Command/RegisterUser.php', 'src/Identity/Domain/Command/RemoveUser.php',
        'src/Identity/Boundary/OneUserPerEmailBoundary.php', 'src/Identity/Application/UserService.php',
    ];

    public static function setUpBeforeClass(): void
    {
        EsdbStandIn::define();
        if (!class_exists('Symfony\\Component\\Uid\\Uuid')) {
            eval('namespace Symfony\\Component\\Uid; final class Uuid { public static function v7(): self { return new self(); } public function toRfc4122(): string { return bin2hex(random_bytes(8)); } }');
        }
        self::loadAll(Fixtures::files('directory', 'esdb'), 'UnknownDirectory', [...self::SHARED, ...self::DIRECTORY]);
        self::loadAll(Fixtures::files('users', 'esdb'), 'UnknownUsers', [...self::SHARED, ...self::USERS]);
        self::loadAll(self::usersWithoutStateMachine(), 'UnknownBareUsers', [...self::SHARED, ...self::USERS]);
    }

    protected function setUp(): void
    {
        Client::reset();
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $paths
     */
    private static function loadAll(array $files, string $prefix, array $paths): void
    {
        // an app without boundaries or guards emits no class for them
        foreach (array_filter($paths, static fn (string $path): bool => isset($files[$path])) as $path) {
            EsdbStandIn::load($files, $prefix, $path);
        }
    }

    /** @return array<string, string> the users app with no state machine, so no state guard answers first */
    private static function usersWithoutStateMachine(): array
    {
        $dir = sys_get_temp_dir() . '/esdm-unknown-subject-' . getmypid();
        @mkdir($dir);
        copy(dirname(__DIR__, 2) . '/examples/users/model/users.esdm.yaml', $dir . '/users.esdm.yaml');
        $model = (new ModelFactory())->create((new DocumentLoader())->loadDirectory($dir));
        unlink($dir . '/users.esdm.yaml');
        rmdir($dir);
        $options = ['namespace' => 'App', 'appName' => 'users', 'wiring' => ['outbound' => [], 'inbound' => []]];

        return (new SymfonyEventSourcingDbAdapter())->generate($model, $options)->files();
    }

    private static function store(string $prefix): object
    {
        $class = $prefix . '\\Shared\\EventStore\\EventStore';
        $connection = $prefix . '\\Shared\\EventStore\\StoreConnection';

        return new $class(new $connection('http://store', 'token'), 'https://test');
    }

    private static function renameCompany(string $id): void
    {
        $service = 'UnknownDirectory\\Listing\\Application\\CompanyService';
        $command = 'UnknownDirectory\\Listing\\Domain\\Command\\RenameCompany';
        (new $service(self::store('UnknownDirectory')))->runRenameCompany(new $command($id, 'Nobody GmbH'), 'corr');
    }

    private static function removeUser(string $prefix, string $id): void
    {
        $service = $prefix . '\\Identity\\Application\\UserService';
        $command = $prefix . '\\Identity\\Domain\\Command\\RemoveUser';
        (new $service(self::store($prefix)))->runRemoveUser(new $command($id), 'corr');
    }

    private static function assertFamilyAnswer(string $prefix, string $command, \Closure $call): void
    {
        try {
            $call();
            self::fail($command . ' was accepted on a subject without events');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf($prefix . '\\Shared\\IllegalTransition', $e, get_class($e) . ': ' . $e->getMessage());
            self::assertSame($command . ' is not allowed while "undefined"', $e->getMessage());
            self::assertSame(['errorCode' => 'ILLEGAL_TRANSITION', 'command' => $command], $e->details());
        }
        self::assertSame([], Client::$events, 'nothing was written');
    }

    /** Catches the plain mutate's populated precondition failing as a lost race (CONCURRENCY_CONFLICT after 3). */
    public function testARenameOfAnUnknownCompanyIsAnIllegalTransition(): void
    {
        self::assertFamilyAnswer('UnknownDirectory', 'rename-company', static fn () => self::renameCompany(self::UNKNOWN));
    }

    /** Catches a boundary mutate without a state guard answering an unknown id as a lost race or a boundary refusal. */
    public function testARemovalOfAnUnknownUserWithoutAStateMachineIsAnIllegalTransition(): void
    {
        self::assertFamilyAnswer('UnknownBareUsers', 'remove-user', static fn () => self::removeUser('UnknownBareUsers', self::UNKNOWN));
    }

    /** Catches the boundary mutate with a state machine drifting from the family answer. */
    public function testARemovalOfAnUnknownUserIsAnIllegalTransition(): void
    {
        self::assertFamilyAnswer('UnknownUsers', 'remove-user', static fn () => self::removeUser('UnknownUsers', self::UNKNOWN));
    }

    /** Catches a check so broad it refuses a known subject: both paths still write on one. */
    public function testKnownSubjectsAreStillWritten(): void
    {
        $company = 'UnknownDirectory\\Listing\\Domain\\Event\\CompanyEvents';
        Client::$events[] = new CloudEvent('0', '/company/c1', constant($company . '::LISTED'), ['payload' => ['id' => 'c1', 'slug' => 'acme', 'name' => 'Acme', 'district' => 'ML', 'branchCodes' => [], 'listedOn' => '2026-01-01'], 'nimbusMeta' => []], new \DateTimeImmutable());
        self::renameCompany('c1');

        $user = 'UnknownBareUsers\\Identity\\Domain\\Event\\UserEvents';
        Client::$events[] = new CloudEvent('2', '/user/u1', constant($user . '::REGISTERED'), ['payload' => ['id' => 'u1', 'email' => 'ada@example.org', 'name' => 'Ada', 'status' => 'active'], 'nimbusMeta' => []], new \DateTimeImmutable());
        self::removeUser('UnknownBareUsers', 'u1');

        self::assertCount(4, Client::$events);
    }
}
