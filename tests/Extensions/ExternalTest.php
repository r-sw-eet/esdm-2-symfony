<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use App\Shared\External\ExternalCall;
use App\Shared\External\Signature;
use Esdm\Generator\Adapter\Common\ExternalSpec;
use Esdm\Generator\Adapter\Common\QuerySpecException;
use Esdm\Generator\Adapter\GeneratedProject;
use PHPUnit\Framework\TestCase;

/** Proposal 0010: wiring validation, the inbound token check, the outbound client and the handler. */
final class ExternalTest extends TestCase
{
    private const SECRET = 'c4-webhook-secret';

    protected function tearDown(): void
    {
        putenv('PSP_WEBHOOK_SECRET');
        putenv('POSTBOX_BASE_URL');
    }

    /** Catches a token check that compares a plain string or accepts a missing secret. */
    public function testTheHmacIsCheckedOverTheRawBody(): void
    {
        $raw = '{"paymentId":"com-1","amount":49}';
        self::assertFalse(Signature::signatureOk('hmac', 'PSP_WEBHOOK_SECRET', hash_hmac('sha256', $raw, ''), $raw), 'no secret set refuses all');

        putenv('PSP_WEBHOOK_SECRET=' . self::SECRET);
        self::assertTrue(Signature::signatureOk('hmac', 'PSP_WEBHOOK_SECRET', hash_hmac('sha256', $raw, self::SECRET), $raw));
        self::assertTrue(Signature::signatureOk('hmac', 'PSP_WEBHOOK_SECRET', 'sha256=' . hash_hmac('sha256', $raw, self::SECRET), $raw));
        self::assertFalse(Signature::signatureOk('hmac', 'PSP_WEBHOOK_SECRET', hash_hmac('sha256', $raw . ' ', self::SECRET), $raw));
        self::assertFalse(Signature::signatureOk('hmac', 'PSP_WEBHOOK_SECRET', self::SECRET, $raw));
        self::assertFalse(Signature::signatureOk('hmac', 'PSP_WEBHOOK_SECRET', null, $raw));
    }

    /** Catches a failed call whose error drops the cause, so a halt shows "no answer" for a refused connection. */
    public function testAFailedCallNamesWhyItGotNoAnswer(): void
    {
        try {
            ExternalCall::send('postbox', 'send', 'POST', 'http://127.0.0.1:1/x', [], [], 1, 0.0);
            self::fail('a closed port answered');
        } catch (\App\Shared\External\CallFailed $e) {
            self::assertMatchesRegularExpression('/refused/i', $e->getMessage());
        }
    }

    /** Catches one Idempotency-Key for all calls of a delivery, an unwired call failing the rest, or rounds over the failed set. */
    public function testEachCallOfADeliveryHasItsOwnKeyAndItsOwnRounds(): void
    {
        $seen = [];
        $first = 0;
        ExternalCall::during('handler_welcome_1', '7', static function () use (&$seen, &$first): void {
            ExternalCall::runEffects([
                static function () use (&$seen, &$first): void {
                    $seen[] = 'a' . ++$first . ' ' . ExternalCall::key();
                    if ($first === 1) {
                        throw new \App\Shared\External\CallFailed('down for now');
                    }
                },
                static function (): void {
                    throw new \App\Shared\External\NotWired('crm.notify is not wired');
                },
                static function () use (&$seen): void {
                    $seen[] = 'c ' . ExternalCall::key();
                },
            ]);
        });

        self::assertSame(['a1 handler_welcome_1:7:0', 'a2 handler_welcome_1:7:0', 'c handler_welcome_1:7:2'], $seen, 'each call to its end in order, keyed by its index; an unwired one is passed over');
    }

    /** Catches an idle read timeout: a provider that drips its answer byte by byte holds the call past the family's 10 s total. */
    public function testACallEndsAfterTheTotalOutboundTimeout(): void
    {
        // the server picks its own free port and names it once it listens, so the call never races its start
        $drip = proc_open([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = (string) stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1), "\\n"; $c = stream_socket_accept($s, 30); fread($c, 8192); fwrite($c, "HTTP/1.1 200 OK\\r\\nContent-Length: 30\\r\\n\\r\\n"); for ($i = 0; $i < 30; $i++) { fwrite($c, "x"); sleep(1); }'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($drip);
        $port = (int) fgets($pipes[1]);
        self::assertGreaterThan(0, $port, 'the server names the port it listens on');
        $started = microtime(true);
        try {
            // the status had arrived: like nimbus, the call counts it and stops reading at the deadline
            self::assertSame(200, ExternalCall::send('postbox', 'send', 'POST', 'http://127.0.0.1:' . $port . '/x', [], [], 1, 0.0));
            self::assertLessThan(12.0, microtime(true) - $started, 'the call took longer than OUTBOUND_TIMEOUT_MS');
        } finally {
            proc_terminate($drip);
            proc_close($drip);
        }
    }

    /** Catches a base url that ignores `${NAME}` or cannot be pointed at a test double. */
    public function testTheBaseUrlComesFromTheEnvWhenTheWiringSaysSo(): void
    {
        putenv('PSP_BASE_URL_TEST=http://mock:9000/psp/');
        self::assertSame('http://mock:9000/psp', ExternalCall::baseUrl('psp', '${PSP_BASE_URL_TEST}'));
        self::assertSame('https://api.postbox.com/v3', ExternalCall::baseUrl('postbox', 'https://api.postbox.com/v3'));
        putenv('POSTBOX_BASE_URL=http://mock:9000/postbox');
        self::assertSame('http://mock:9000/postbox', ExternalCall::baseUrl('postbox', 'https://api.postbox.com/v3'));
        putenv('PSP_BASE_URL_TEST');
    }

    /** Catches a route that writes an event itself instead of sending exactly one command. */
    public function testTheRouteChecksTheTokenFirstAndSendsOneCommand(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $hooks = Fixtures::files('external-systems', $target)['src/External/PspHooksController.php'];

            self::assertStringContainsString("#[Route('/hooks/psp/payment-settled'", $hooks);
            self::assertStringContainsString("static fn (array \$body): array => ['id' => (\$body['paymentId'] ?? null), 'amount' => (\$body['amount'] ?? null)]", $hooks);
            self::assertStringContainsString("'/billing/settle-payment'", $hooks);
            self::assertLessThan(strpos($hooks, 'json_decode($raw'), strpos($hooks, 'Signature::signatureOk('), 'the token is checked before the body is read');
            self::assertStringNotContainsString('EventStore', $hooks);
        }
    }

    /** Catches an outbound call bound to the wrong field, or made inside the write path. */
    public function testTheHandlerCallsPostboxWithTheMappedBodyAfterTheCommit(): void
    {
        $files = Fixtures::files('external-systems', 'pg');
        $client = $files['src/External/PostboxClient.php'];
        $handler = $files['src/External/SendWelcomeMailHandler.php'];

        self::assertStringContainsString("'to' => (static fn (mixed \$v): mixed => \$v === null ? null : (string) \$v)((((\$event)['email'] ?? null)))", $client);
        self::assertStringContainsString("'templateId' => 12,", $client);
        self::assertStringContainsString("ExternalCall::runEffects([\n            fn () => \$this->postbox->sendTransactionalTemplate(\$event),\n        ], 'send-welcome-mail');", $handler);
        self::assertStringContainsString("return ['storefront.company.listed'];", $handler);
        self::assertStringNotContainsString('Postbox', $files['src/Listing/Application/CompanyService.php']);
        // a handler is a subscription of the worker role, never of the api
        self::assertStringContainsString("'process' => [PHP_BINARY, 'bin/console', 'app:process-managers'],", $files['src/Shared/Console/WorkerCommand.php']);
    }

    /** Catches a capability with neither call nor route that silently does nothing (0010 W1). */
    public function testAnUnwiredCapabilityThrows(): void
    {
        $model = Fixtures::model('external-systems');
        $project = new GeneratedProject();
        ExternalSpec::emit($project, 'App', $model, ['outbound' => [], 'inbound' => []]);

        self::assertStringContainsString("throw new NotWired('postbox.send-transactional-template is not wired');", $project->files()['src/External/PostboxClient.php']);
    }

    /** Catches wiring that is trusted: a wrong side, an unknown capability, a secret as env name. */
    public function testBadWiringIsAGeneratorError(): void
    {
        $model = Fixtures::model('external-systems');
        $cases = [
            '0010-E1' => ['outbound' => [], 'inbound' => ['postbox' => ['system' => 'postbox', 'routes' => []]]],
            '0010-E2' => ['outbound' => ['postbox' => ['system' => 'postbox', 'calls' => ['send-sms' => ['method' => 'POST', 'path' => '/sms']]]], 'inbound' => []],
            '0010-E3' => ['outbound' => ['postbox' => ['system' => 'postbox', 'auth' => ['kind' => 'bearer', 'env' => 'xkeysib-0123456789abcdef0123456789abcdef0123456789'], 'calls' => []]], 'inbound' => []],
            '0010-E4' => ['outbound' => [], 'inbound' => ['psp' => ['system' => 'psp', 'routes' => ['r' => ['capability' => 'receive-payment-settled', 'path' => '/hooks/psp/x', 'payload' => '{ id: paymentId }', 'command' => ['boundedContext' => 'billing', 'aggregate' => 'payment', 'name' => 'settle-payment']]]]]],
        ];
        foreach ($cases as $rule => $wiring) {
            try {
                ExternalSpec::emit(new GeneratedProject(), 'App', $model, $wiring);
                self::fail($rule . ' was accepted');
            } catch (QuerySpecException $e) {
                self::assertSame($rule, $e->rule);
            }
        }
    }

    /** Catches a console that cannot tell a wired call from a stub or a served route (0010 §4). */
    public function testTheCatalogListsEveryDoor(): void
    {
        $catalog = json_decode(Fixtures::files('external-systems', 'esdb')['src/Dev/catalog.json'], true);
        $systems = array_column($catalog['externalSystems'], null, 'name');

        self::assertSame(['create-charge'], $systems['psp']['calls']);
        self::assertSame([], $systems['psp']['stubs']);
        self::assertSame('/hooks/psp/payment-settled', $systems['psp']['routes'][0]['path']);
        self::assertSame(['send-transactional-template'], $systems['postbox']['calls']);
    }

    /** Catches a create factory that reads aggregate state in its static scope (a fatal on the first webhook). */
    public function testACreateCommandFillsAnUncarriedEventFieldFromItsDefault(): void
    {
        $payment = Fixtures::files('external-systems', 'pg')['src/Billing/Domain/Payment.php'];
        self::assertStringContainsString("'status' => 'settled',", $payment);
        self::assertDoesNotMatchRegularExpression('/static function settlePayment[^}]*\$this->/s', $payment);
    }
}
