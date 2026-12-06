<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * symfony-eventsourcingdb: an id the store cannot hold as a subject answers like an unknown id (409),
 * while every other store failure stays an error. The emitted EventStore runs against a stand-in client.
 */
final class MalformedSubjectTest extends TestCase
{
    private const NS = 'MalformedSubjectTest';

    /** The store's own answers, as EventSourcingDB 1.3.0 gave them for a read, a write and a bad event type. */
    private const REFUSED_READ = "Failed to read events, subject is malformed: expected a slash-separated path such as '/books/42'\n";
    private const REFUSED_WRITE = "Failed to write events, subject is malformed: expected a slash-separated path such as '/books/42'\n";
    private const BAD_TYPE = "Failed to write events, event type is malformed: expected a reverse domain name such as 'io.eventsourcingdb.library.book-acquired'\n";

    /** @var array<string, string> */
    private static array $files = [];

    public static function setUpBeforeClass(): void
    {
        self::$files = Fixtures::files('todo', 'esdb');
        EsdbStandIn::define();
        foreach (['DomainViolation', 'ConcurrencyViolation', 'MalformedSubject', 'IllegalTransition'] as $class) {
            self::load('src/Shared/' . $class . '.php', self::NS . '\\Shared', $class);
        }
        foreach (['StoreConnection', 'EventStore'] as $class) {
            self::load('src/Shared/EventStore/' . $class . '.php', self::NS . '\\Shared\\EventStore', $class);
        }
    }

    private static function load(string $path, string $namespace, string $class): void
    {
        EsdbStandIn::load(self::$files, self::NS, $path);
    }

    private static function store(\RuntimeException $failure): object
    {
        \Thenativeweb\Eventsourcingdb\Client::reset();
        \Thenativeweb\Eventsourcingdb\Client::$fail = $failure;
        $class = self::NS . '\\Shared\\EventStore\\EventStore';

        $connection = self::NS . '\\Shared\\EventStore\\StoreConnection';

        return new $class(new $connection('http://store', 'token'), 'https://test');
    }

    /** Catches a read or a write that lets the store's 400 for a malformed subject through as a 500. */
    public function testARefusedSubjectIsAMalformedSubject(): void
    {
        try {
            iterator_to_array(self::store(new \RuntimeException(self::REFUSED_READ, 400))->load('/task/bad$.~:@ü'));
            self::fail('the read raised nothing');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::NS . '\\Shared\\MalformedSubject', $e, $e->getMessage());
        }
        try {
            self::store(new \RuntimeException(self::REFUSED_WRITE, 400))->append('/task/bad$.~:@ü', [], 'c', 'pristine');
            self::fail('the write raised nothing');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf(self::NS . '\\Shared\\MalformedSubject', $e, $e->getMessage());
        }
    }

    /** Catches a mapping so broad it swallows other store failures: a bad event type, a 500, no connection. */
    public function testOtherStoreFailuresStayErrors(): void
    {
        $failures = [
            new \RuntimeException(self::BAD_TYPE, 400),
            new \RuntimeException('Internal HttpClient: cURL handle execution failed with error: SSL certificate problem: self-signed certificate', 0),
        ];
        foreach ($failures as $failure) {
            foreach (['load', 'append'] as $call) {
                $store = self::store($failure);
                try {
                    $call === 'load' ? iterator_to_array($store->load('/task/1')) : $store->append('/task/1', [], 'c', 'pristine');
                    self::fail($call . ' raised nothing');
                } catch (\RuntimeException $e) {
                    self::assertSame($failure, $e, $call . ': ' . $failure->getMessage());
                }
            }
        }
    }

    /** Catches a store answer 5xx or 429 read as a final error: the store is out of reach for now, as nimbus's `unreachable`. */
    public function testAStoreThatAnswers5xxOr429IsUnreachableForNow(): void
    {
        $cut = 'Internal HttpClient: cURL handle execution failed with error: transfer closed with 900 bytes remaining to read';
        foreach ([500, 503, 429, $cut] as $status) {
            // R6-7: a transfer the transport broke is an outage on every call, as a 5xx is
            $failure = is_int($status) ? new \RuntimeException('Failed to read events, ' . $status, $status) : new \RuntimeException($status);
            $calls = [
                'load' => static fn (object $s): mixed => iterator_to_array($s->load('/task/1')),
                'append' => static fn (object $s): mixed => $s->append('/task/1', [], 'c', 'pristine'),
                'head' => static fn (object $s): mixed => $s->head(),
                'after' => static fn (object $s): mixed => $s->after(0, 10),
                'recent' => static fn (object $s): mixed => $s->recent(5),
            ];
            foreach ($calls as $call => $run) {
                try {
                    $run(self::store($failure));
                    self::fail($call . ' raised nothing');
                } catch (\RuntimeException $e) {
                    self::assertTrue(\App\Shared\Subscription\Failure::isTransient($e), "$call $status: " . $e::class);
                    self::assertSame($failure, $e->getPrevious() ?? $e, "$call $status keeps the store's answer as its cause");
                }
            }
        }
    }

    /** Catches a controller that answers a refused subject with anything but the unknown-id 409. */
    public function testTheControllerAnswersARefusedSubjectLikeAnUnknownId(): void
    {
        $controller = self::$files['src/Tasks/Api/TasksController.php'];
        self::assertStringContainsString("[\$status, \$body, \$headers] = Errors::toHttp(\$e, 'rename-task');", $controller);
        // the one mapping: a refused subject is answered as the unknown id of the command
        self::assertStringContainsString("if (\$error instanceof MalformedSubject) {\n            \$error = self::invalidId(\$command);", self::$files['src/Shared/Errors.php']);
        self::assertStringContainsString("return new IllegalTransition(\$command, 'undefined');", self::$files['src/Shared/Errors.php']);
        self::assertStringNotContainsString('IllegalTransition', $controller);
        $class = self::NS . '\\Shared\\IllegalTransition';
        $answer = new $class('rename-task', 'undefined');
        self::assertSame('rename-task is not allowed while "undefined"', $answer->getMessage());
        self::assertSame(['errorCode' => 'ILLEGAL_TRANSITION', 'command' => 'rename-task'], $answer->details());
    }
}
