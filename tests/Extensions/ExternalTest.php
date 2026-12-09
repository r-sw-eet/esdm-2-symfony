<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Extensions;

use App\Shared\External\Signature;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** Proposal 0010: the inbound token check and the settings of the wiring. */
final class ExternalTest extends TestCase
{
    private const SECRET = 'c4-webhook-secret';

    protected function tearDown(): void
    {
        putenv('PSP_WEBHOOK_SECRET');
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

    /** Catches a create factory that reads aggregate state in its static scope (a fatal on the first webhook). */
    public function testACreateCommandFillsAnUncarriedEventFieldFromItsDefault(): void
    {
        $payment = Fixtures::files('external-systems', 'pg')['src/Billing/Domain/Payment.php'];
        self::assertStringContainsString("'status' => 'settled',", $payment);
        self::assertDoesNotMatchRegularExpression('/static function settlePayment[^}]*\$this->/s', $payment);
    }

    /** Catches settings the app reads and the compose file does not hand on, and a value written into it. */
    public function testTheComposeFileHandsOnTheSettingsOfTheWiring(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $services = Yaml::parse(Fixtures::files('external-systems', $target)['compose.yaml'])['services'];
            $names = ['POSTBOX_API_KEY', 'POSTBOX_BASE_URL', 'PSP_API_KEY', 'PSP_BASE_URL', 'PSP_WEBHOOK_SECRET'];
            foreach (['api', 'worker'] as $role) {
                $given = array_filter($services[$role]['environment'], static fn (string $name): bool => preg_match('/^(POSTBOX|PSP)_/', $name) === 1, ARRAY_FILTER_USE_KEY);
                self::assertSame(array_combine($names, array_map(static fn (string $name): string => '${' . $name . ':-}', $names)), $given, $target . ' ' . $role);
            }
        }
    }
}
