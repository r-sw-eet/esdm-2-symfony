<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Every refusal the app answers carries the 0004 envelope with `details.errorCode` (1001 M4), the inbound
 * webhook routes included. Drives the emitted controller where the app's libraries are loaded (the app image).
 */
final class RefusalEnvelopeTest extends TestCase
{
    /** Catches a webhook route that refuses a bad token or a body that is no object without an errorCode. */
    public function testTheInboundRoutesNameTheirRefusal(): void
    {
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(Request::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!is_string($autoload) || $autoload === '' || !class_exists(Request::class)) {
            self::markTestSkipped('needs the app image: ESDM_TEST_MONGO_AUTOLOAD and Symfony');
        }
        foreach (['pg', 'esdb'] as $target) {
            $ns = 'Envelope' . ucfirst($target);
            foreach (['CallLog', 'Signature'] as $class) {
                Fixtures::load(str_replace('App\\', $ns . '\\', (string) file_get_contents(dirname(__DIR__, 2) . '/runtime/Shared/External/' . $class . '.php')), $ns . '\\Shared\\External', $class);
            }
            $controller = Fixtures::load(str_replace('App\\', $ns . '\\', Fixtures::files('external-systems', $target)['src/External/PspHooksController.php']), $ns . '\\External', 'PspHooksController');
            $kernel = $this->createStub(HttpKernelInterface::class);
            $calls = $this->createStub($ns . '\\Shared\\External\\CallLog');
            $hooks = new $controller($kernel, $calls);
            putenv('PSP_WEBHOOK_SECRET=s3cret');
            try {
                $unsigned = $hooks->receivePaymentSettled(Request::create('/hooks/psp/payment-settled', 'POST', [], [], [], [], '{"paymentId":"p-1"}'));
                self::assertSame(401, $unsigned->getStatusCode(), $target);
                self::assertSame(['error' => 'UNAUTHORIZED', 'errorCode' => 'UNAUTHORIZED'], $this->kind($unsigned->getContent()), $target);

                $list = '[1,2]';
                $signed = Request::create('/hooks/psp/payment-settled', 'POST', [], [], [], ['HTTP_X_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $list, 's3cret')], $list);
                $notAnObject = $hooks->receivePaymentSettled($signed);
                self::assertSame(400, $notAnObject->getStatusCode(), $target);
                self::assertSame(['error' => 'INVALID_INPUT', 'errorCode' => 'INVALID_INPUT'], $this->kind($notAnObject->getContent()), $target);
            } finally {
                putenv('PSP_WEBHOOK_SECRET');
            }
        }
    }

    /** @return array{error: mixed, errorCode: mixed} */
    private function kind(string|false $body): array
    {
        $answer = json_decode((string) $body, true);

        return ['error' => $answer['error'] ?? null, 'errorCode' => $answer['details']['errorCode'] ?? null];
    }
}
