<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * Policies and process managers on both targets: a lost race is transient, so the reaction is
 * retried and its command kept; only a domain refusal (any other 4xx) is final.
 */
final class PolicyRetryTest extends TestCase
{
    private const ESDB = 'PolicyRetryTest\\Esdb';
    private const PM = 'PolicyRetryTest\\Pm';

    public static function setUpBeforeClass(): void
    {
        $esdb = Fixtures::files('library', 'esdb');
        self::loadShared($esdb, self::ESDB);
        foreach ([
            'src/Shared/EventStore/StoredEvent.php', 'src/Shared/EventStore/EventConsumer.php', 'src/Fines/Domain/Event/FineEvents.php',
            'src/Members/Domain/Command/BlockReader.php',
        ] as $path) {
            EsdbStandIn::load($esdb, self::ESDB, $path);
        }
        // the service a policy calls, refusing as the test says; the real one needs a store
        eval('namespace ' . self::ESDB . '\\Members\\Application; final class ReaderService { public static ?\\Throwable $throw = null; public static int $calls = 0; public static ?string $causation = null;'
            . ' public function runBlockReader(object $command, string $correlationId = "", ?string $causation = null): void { self::$calls++; self::$causation = $causation; if (self::$throw !== null) { throw self::$throw; } } }');
        EsdbStandIn::load($esdb, self::ESDB, 'src/Members/Policy/BlockOnFeePolicy.php');

        self::defineKernel();
        $trials = Fixtures::files('trials', 'esdb');
        self::loadShared($trials, self::PM);
        foreach (['src/Shared/Process/CommandBus.php', 'src/Shared/Process/CommandRejected.php', 'src/Shared/Subscription/TransientFailure.php', 'src/Shared/Process/KernelCommandBus.php'] as $path) {
            EsdbStandIn::load($trials, self::PM, $path);
        }
    }

    /** @param array<string, string> $files the shared domain errors and the Errors module, base class first */
    private static function loadShared(array $files, string $prefix): void
    {
        $shared = array_filter(array_keys($files), static fn (string $path): bool => preg_match('#^src/Shared/[A-Za-z]+\.php$#', $path) === 1 && str_contains($files[$path], 'DomainViolation'));
        usort($shared, static fn (string $a, string $b): int => [!str_ends_with($a, '/DomainViolation.php'), str_ends_with($a, '/Errors.php'), $a] <=> [!str_ends_with($b, '/DomainViolation.php'), str_ends_with($b, '/Errors.php'), $b]);
        foreach ($shared as $path) {
            EsdbStandIn::load($files, $prefix, $path);
        }
    }

    /** One emitter above the store seam: the PostgreSQL target runs the very same policy. */
    public function testBothTargetsRunThisPolicy(): void
    {
        self::assertSame(Fixtures::files('library', 'esdb')['src/Members/Policy/BlockOnFeePolicy.php'], Fixtures::files('library', 'pg')['src/Members/Policy/BlockOnFeePolicy.php']);
    }

    private static function defineKernel(): void
    {
        if (interface_exists('Symfony\\Component\\HttpKernel\\HttpKernelInterface', false)) {
            return;
        }
        eval(<<<'PHP'
            namespace Symfony\Component\HttpFoundation;

            final class Request
            {
                public object $attributes;

                public function __construct()
                {
                    $this->attributes = new class () {
                        /** @var array<string, mixed> */
                        public array $all = [];

                        public function set(string $key, mixed $value): void
                        {
                            $this->all[$key] = $value;
                        }

                        public function get(string $key, mixed $default = null): mixed
                        {
                            return $this->all[$key] ?? $default;
                        }
                    };
                }

                public static function create(string $uri, string $method = 'GET', array $parameters = [], array $cookies = [], array $files = [], array $server = [], $content = null): self
                {
                    return new self();
                }
            }

            final class Response
            {
                public object $headers;

                /** @param array<string, string> $headers */
                public function __construct(private string $content, private int $status, array $headers = [])
                {
                    $this->headers = new class ($headers) {
                        /** @param array<string, string> $all */
                        public function __construct(public array $all)
                        {
                        }

                        public function has(string $key): bool
                        {
                            return array_key_exists($key, $this->all);
                        }
                    };
                }

                public function getStatusCode(): int { return $this->status; }
                public function getContent(): string|false { return $this->content; }
            }
            PHP);
        eval(<<<'PHP'
            namespace Symfony\Component\HttpKernel;

            use Symfony\Component\HttpFoundation\Request;
            use Symfony\Component\HttpFoundation\Response;

            interface HttpKernelInterface
            {
                public const SUB_REQUEST = 2;

                public function handle(Request $request, int $type = 1, bool $catch = true): Response;
            }
            PHP);
    }

    /** @return list<array{0: string, 1: \Closure(\Throwable): void}> the policy, run on one fine-charged event */
    private static function policies(): array
    {
        $esdb = self::ESDB . '\\Members\\Policy\\BlockOnFeePolicy';
        $stored = self::ESDB . '\\Shared\\EventStore\\StoredEvent';
        $esdbService = self::ESDB . '\\Members\\Application\\ReaderService';

        return [
            ['symfony', static function (\Throwable $e) use ($esdb, $stored, $esdbService): void {
                $esdbService::$throw = $e;
                (new $esdb(new $esdbService()))->onBlockOnFee(new $stored('5', '/fine/f1', constant(self::ESDB . '\\Fines\\Domain\\Event\\FineEvents::FINE_CHARGED'), ['readerId' => 'r1'], 'corr', new \DateTimeImmutable()));
            }],
        ];
    }

    /** Catches a policy that catches every failure and drops its command, a lost race included. */
    public function testALostRaceInAPolicyIsRetriedNotDropped(): void
    {
        foreach (self::policies() as [$target, $run]) {
            $ns = self::ESDB;
            $lost = call_user_func([$ns . '\\Shared\\ConcurrencyViolation', 'lostRaces'], 'block-reader', '/reader/r1', 3);
            try {
                $run($lost);
                self::fail($target . ': the lost race was swallowed');
            } catch (\RuntimeException $e) {
                self::assertSame($lost, $e, $target);
            }
            // the subscription rule sees a transient failure and retries the event
            self::assertTrue(\App\Shared\Subscription\Failure::isTransient($e), $target);
        }
    }

    /** Catches a policy that retries a domain refusal, or lets it halt the subscription. */
    public function testADomainRefusalInAPolicyIsFinal(): void
    {
        foreach (self::policies() as [$target, $run]) {
            $ns = self::ESDB;
            $class = $ns . '\\Shared\\IllegalTransition';
            $run(new $class('block-reader', 'closed'));
            self::addToAssertionCount(1);
        }
    }

    /** Catches a policy whose infrastructure failure is swallowed instead of reaching the subscription rule. */
    public function testAnInfrastructureFailureInAPolicyReachesTheSubscriptionRule(): void
    {
        foreach (self::policies() as [$target, $run]) {
            $down = new \RuntimeException('Failed to connect to esdb port 3000: Connection refused');
            try {
                $run($down);
                self::fail($target . ': the failure was swallowed');
            } catch (\RuntimeException $e) {
                self::assertSame($down, $e, $target);
            }
        }
    }

    /** Catches the process managers' bus turning a 409 CONCURRENCY_CONFLICT into a final rejection, which drops the command. */
    public function testAProcessManagerCommandThatLostARaceStaysTransient(): void
    {
        $bus = self::PM . '\\Shared\\Process\\KernelCommandBus';
        $answer = static fn (int $status, array $body): object => new $bus(new class ($status, $body) implements \Symfony\Component\HttpKernel\HttpKernelInterface {
            public function __construct(private int $status, private array $body)
            {
            }

            public function handle(\Symfony\Component\HttpFoundation\Request $request, int $type = 1, bool $catch = true): \Symfony\Component\HttpFoundation\Response
            {
                return new \Symfony\Component\HttpFoundation\Response((string) json_encode($this->body), $this->status);
            }
        });

        foreach (['CONCURRENCY_CONFLICT', 'CONCURRENT_WRITE'] as $code) {
            try {
                $answer(409, ['error' => 'CONFLICT', 'message' => 'move-to-free-plan lost 3 concurrent writes', 'details' => ['errorCode' => $code]])->dispatch('move-to-free-plan', ['id' => 'a'], 'cmd-1');
                self::fail($code . ' raised nothing');
            } catch (\RuntimeException $e) {
                self::assertInstanceOf(\App\Shared\Subscription\TransientFailure::class, $e, $code);
                self::assertNotInstanceOf(self::PM . '\\Shared\\Process\\CommandRejected', $e, $code);
            }
        }
        try {
            $answer(409, ['error' => 'CONFLICT', 'message' => 'move-to-free-plan is not allowed while "free"', 'details' => ['errorCode' => 'ILLEGAL_TRANSITION']])->dispatch('move-to-free-plan', ['id' => 'a'], 'cmd-2');
            self::fail('the refusal raised nothing');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::PM . '\\Shared\\Process\\CommandRejected', $e, 'a domain refusal stays final');
        }
    }

    /** Catches the bus treating a refusal of the command itself as final, which drops it after one send instead of three. */
    public function testAProcessManagerCommandTheWriteSideRefusesItselfCountsAsAnAttempt(): void
    {
        $bus = self::PM . '\\Shared\\Process\\KernelCommandBus';
        $header = constant(self::PM . '\\Shared\\Errors::REFUSAL_HEADER');
        $answer = static fn (int $status, array $body, array $headers = []): object => new $bus(new class ($status, $body, $headers) implements \Symfony\Component\HttpKernel\HttpKernelInterface {
            public function __construct(private int $status, private array $body, private array $headers)
            {
            }

            public function handle(\Symfony\Component\HttpFoundation\Request $request, int $type = 1, bool $catch = true): \Symfony\Component\HttpFoundation\Response
            {
                return new \Symfony\Component\HttpFoundation\Response((string) json_encode($this->body), $this->status, $this->headers);
            }
        });
        $refusals = [
            'invalid id' => [409, ['error' => 'CONFLICT', 'message' => 'move-to-free-plan has an invalid id', 'details' => ['errorCode' => 'ILLEGAL_TRANSITION']], [$header => 'command']],
            'malformed payload' => [400, ['error' => 'BAD_REQUEST', 'message' => 'plan is missing', 'details' => []], []],
            'schema conflict' => [409, ['error' => 'CONFLICT', 'message' => 'schema conflict', 'details' => ['errorCode' => 'SCHEMA_CONFLICT']], [$header => 'command']],
        ];
        foreach ($refusals as $kind => [$status, $body, $headers]) {
            try {
                $answer($status, $body, $headers)->dispatch('move-to-free-plan', ['id' => 'a'], 'cmd-3');
                self::fail($kind . ' raised nothing');
            } catch (\RuntimeException $e) {
                self::assertNotInstanceOf(self::PM . '\\Shared\\Process\\CommandRejected', $e, $kind);
                self::assertNotInstanceOf(\App\Shared\Subscription\TransientFailure::class, $e, $kind);
                self::assertStringContainsString('cmd-3', $e->getMessage(), $kind . ' names the command');
            }
        }
    }

    /** Catches the write side answering a domain refusal and a refusal of the command itself alike, so no sender can tell them apart. */
    public function testTheWriteSideMarksOnlyARefusalOfTheCommandItself(): void
    {
        $errors = self::PM . '\\Shared\\Errors';
        $header = constant($errors . '::REFUSAL_HEADER');
        $domain = $errors::illegalTransition('move-to-free-plan', 'free');
        self::assertSame([], $errors::toHttp($domain, 'move-to-free-plan')[2]);
        self::assertTrue($errors::isRefusal($domain));
        $invalid = self::violation('INVALID_ID');
        self::assertSame([$header => 'command'], $errors::toHttp($invalid, 'move-to-free-plan')[2]);
        self::assertFalse($errors::isRefusal($invalid));
        // a subject the store cannot hold has no aggregate: refused like an unknown one, with no header
        $malformed = new (self::PM . '\\Shared\\MalformedSubject')('/plan/a/b');
        self::assertSame([], $errors::toHttp($malformed, 'move-to-free-plan')[2]);
        self::assertTrue($errors::isRefusal($malformed));
    }

    /** Catches a policy that ends the reaction on a refusal of the command itself instead of letting the subscription rule count it. */
    public function testARefusalOfThePolicyCommandItselfReachesTheSubscriptionRule(): void
    {
        foreach (self::policies() as [$target, $run]) {
            $invalid = new \RuntimeException('schema conflict: the event does not match its schema', 409);
            try {
                $run($invalid);
                self::fail($target . ': the refusal was swallowed');
            } catch (\Throwable $e) {
                self::assertSame($invalid, $e, $target);
                self::assertFalse(\App\Shared\Subscription\Failure::isTransient($e), $target . ': it counts as a failure');
            }
        }
    }

    /**
     * Catches a reaction's create on a subject that already has events read as a domain refusal: only the three
     * domain codes are final (1002 section 6); a replayed create is a no-op by its causation before it gets here.
     */
    public function testASubjectNotPristineAnswerToAPolicyCommandCountsAsAFailedAttempt(): void
    {
        foreach (self::policies() as [$target, $run]) {
            $taken = new (self::ESDB . '\\Shared\\SubjectNotPristine')('/reader/r-1');
            $thrown = null;
            try {
                $run($taken);
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            self::assertSame($taken, $thrown, $target . ': SUBJECT_NOT_PRISTINE must reach the subscription rule, not end as final');
            self::assertFalse(\App\Shared\Subscription\Failure::isTransient($taken), $target . ': it counts');
            self::assertFalse(\App\Shared\Subscription\Failure::isDomainRefusal($taken), $target);
        }
    }

    /** Catches a policy that halts on a subject the store cannot hold: no aggregate lives there, so it is an unknown one. */
    public function testASubjectTheStoreCannotHoldIsAFinalRefusalOfThePolicyCommand(): void
    {
        foreach (self::policies() as [$target, $run]) {
            $run(new (self::ESDB . '\\Shared\\MalformedSubject')('/reader/bad$.~:@ü'));
            self::assertTrue(\App\Shared\Subscription\Failure::isDomainRefusal(new (self::ESDB . '\\Shared\\MalformedSubject')('/reader/x')), $target);
        }
    }

    /** A violation of the generated app with any error code, as a refusal of the command itself carries. */
    private static function violation(string $code): \RuntimeException
    {
        $class = 'CodedViolation' . $code;
        if (!class_exists(self::PM . '\\Shared\\' . $class, false)) {
            eval(sprintf('namespace %s\\Shared; final class %s extends DomainViolation { public function errorCode(): string { return %s; } }', self::PM, $class, var_export($code, true)));
        }

        return new (self::PM . '\\Shared\\' . $class)('the store refuses the command');
    }
}
