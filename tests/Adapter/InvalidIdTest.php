<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use App\Shared\EventStore\Write;
use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * A caller-assigned id both stores cannot address is refused before the write (blueprint `assert_safe_id`):
 * 400 INVALID_INPUT with errorCode INVALID_ID, which a reaction counts like any refused input.
 */
final class InvalidIdTest extends TestCase
{
    private const NS = 'InvalidIdTest';

    /** Catches a create that stores or answers 409 for an id with a space, a slash, a non-ASCII letter or a dot path. */
    public function testACreateRefusesAnIdTheStoresCannotAddress(): void
    {
        $files = Fixtures::files('external-systems', 'esdb');
        EsdbStandIn::define();
        foreach (['DomainViolation', 'MalformedSubject', 'IllegalTransition', 'GuardViolation', 'ConcurrencyViolation', 'SubjectNotPristine', 'InvalidId', 'Errors'] as $class) {
            if (isset($files['src/Shared/' . $class . '.php'])) {
                EsdbStandIn::load($files, self::NS, 'src/Shared/' . $class . '.php');
            }
        }
        $invalid = self::NS . '\\Shared\\InvalidId';
        $errors = self::NS . '\\Shared\\Errors';
        [$status, $body, $headers] = $errors::toHttp(new $invalid('a b'), 'register-company');
        self::assertSame(400, $status);
        self::assertSame(['error' => 'INVALID_INPUT', 'message' => 'The id may only hold letters, digits, _ and -', 'details' => ['errorCode' => 'INVALID_ID']], $body);
        self::assertSame([$errors::REFUSAL_HEADER => 'command'], $headers, 'the command itself was refused: a reaction counts it');

        foreach (['src/Listing/Application/CompanyService.php', 'src/Billing/Application/PaymentService.php'] as $service) {
            self::assertMatchesRegularExpression('/\$id = \$command->\w+ === \'\' \? Write::mintedId\(\$causation\) : \$command->\w+;\n        Write::assertCallerId\(\$id\);/', $files[$service], $service);
        }
    }

    /** Catches an id rule other than the family's SAFE_ID `^[A-Za-z0-9_-]+$`, the subject alphabet EventSourcingDB 1.3.0 accepts. */
    public function testTheIdRuleIsTheFamilys(): void
    {
        $files = Fixtures::files('external-systems', 'esdb');
        foreach (['DomainViolation', 'InvalidId'] as $class) {
            if (!class_exists('App\\Shared\\' . $class) && isset($files['src/Shared/' . $class . '.php'])) {
                Fixtures::load($files['src/Shared/' . $class . '.php'], 'App\\Shared', $class);
            }
        }
        $refused = [];
        foreach (['abc-1_x', 'A9', 'a.b', 'a~b', '...', 'a:b', 'a@b', 'a+b', 'a=b', "a'b", 'a%b', 'a b', 'a/b', '.', '..', 'grün', '', 'a?b'] as $id) {
            try {
                Write::assertCallerId($id);
            } catch (\RuntimeException $e) {
                $refused[] = $id;
                self::assertSame('INVALID_ID', $e->errorCode());
            }
        }
        self::assertSame(['a.b', 'a~b', '...', 'a:b', 'a@b', 'a+b', 'a=b', "a'b", 'a%b', 'a b', 'a/b', '.', '..', 'grün', '', 'a?b'], $refused);
    }

    /** Catches a minted id that is not a UUIDv7 (RFC 9562), or one minted later that sorts earlier. */
    public function testAnIdMintedWithoutCausationIsAUuidV7ThatSortsLater(): void
    {
        $autoload = getenv('ESDM_TEST_MONGO_AUTOLOAD');
        if (is_string($autoload) && $autoload !== '' && !class_exists(\Symfony\Component\Uid\Uuid::class)) {
            require_once $autoload;
            $own = require dirname(__DIR__, 2) . '/vendor/autoload.php';
            $own->unregister();
            $own->register(true);
        }
        if (!class_exists(\Symfony\Component\Uid\Uuid::class)) {
            self::markTestSkipped('needs the app\'s libraries (ESDM_TEST_MONGO_AUTOLOAD)');
        }
        $ids = [];
        for ($i = 0; $i < 50; $i++) {
            $ids[] = Write::mintedId(null);
        }
        foreach ($ids as $id) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        }
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        self::assertSame($ids, $sorted, 'ids minted later sort later, within one millisecond too');
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-/', Write::mintedId('policy_p_1:7:0'), 'a reaction keeps UUIDv5 of its causation');
    }
}
