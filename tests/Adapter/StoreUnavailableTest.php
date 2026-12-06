<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\Http\StoreUnavailable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * An error no controller answered leaves in the family envelope: a store without an answer is 503
 * SERVICE_UNAVAILABLE / STORE_UNAVAILABLE (a bare 500 page hid a stalled store). Runs in the app image.
 */
final class StoreUnavailableTest extends TestCase
{
    protected function setUp(): void
    {
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (!is_string($autoload) || $autoload === '') {
            self::markTestSkipped('needs the app image (ESDM_TEST_MONGO_AUTOLOAD)');
        }
        if (!class_exists(ExceptionEvent::class, false)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
    }

    /** @return array{int, array<string, mixed>} */
    private function answer(\Throwable $error): array
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ExceptionEvent($kernel, Request::create('/x', 'POST'), HttpKernelInterface::MAIN_REQUEST, $error);
        (new StoreUnavailable())($event);
        $response = $event->getResponse();
        self::assertNotNull($response);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    public function testAStoreWithoutAnAnswerIs503StoreUnavailable(): void
    {
        [$status, $body] = $this->answer(new \PDOException('SQLSTATE[08006] [7] connection to server at "eventstore" failed: timeout expired'));
        self::assertSame(503, $status);
        self::assertSame(['SERVICE_UNAVAILABLE', 'STORE_UNAVAILABLE'], [$body['error'], $body['details']['errorCode']]);
    }

    /** Catches a framework error (no route, wrong method) answered with the framework's HTML page instead of the envelope. */
    public function testAFrameworkHttpErrorKeepsItsStatusInTheEnvelope(): void
    {
        [$status, $body] = $this->answer(new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('No route found for "GET /nowhere"'));
        self::assertSame(404, $status);
        self::assertSame(['error' => 'NOT_FOUND', 'message' => 'No route found for "GET /nowhere"', 'details' => ['errorCode' => 'NOT_FOUND']], $body);

        [$status, $body] = $this->answer(new \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException(['POST'], 'No route found: Method Not Allowed'));
        self::assertSame([405, 'METHOD_NOT_ALLOWED', 'METHOD_NOT_ALLOWED'], [$status, $body['error'], $body['details']['errorCode']]);
    }

    /** Catches a 500 whose body carries the cause (a class name, a message) instead of the family's fixed answer. */
    public function testAnyOtherErrorIsTheFamilys500WithoutItsCause(): void
    {
        [$status, $body] = $this->answer(new \TypeError('secret detail of the failure'));
        self::assertSame(500, $status);
        self::assertSame(['error' => 'INTERNAL_SERVER_ERROR', 'message' => 'Internal server error', 'details' => ['errorCode' => 'INTERNAL_SERVER_ERROR']], $body);
    }
}
