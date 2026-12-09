<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** What a command over HTTP is refused for, and what its events carry, on the real event store. */
final class CommandRouteTest extends LiveTestCase
{
    private const OPTIONAL_ID = [[
        'file' => 'model/storefront.esdm.yaml',
        'from' => "required: [id, name, email]\npublishes: [listed]",
        'to' => "required: [name, email]\npublishes: [listed]",
    ]];

    private const CHARGE_UNDER_ADMITS = [
        'file' => 'model/fine.statemachine.yaml',
        'from' => "admits:\n",
        'to' => "admits:\n  - { command: charge-fine, from: [paid], when: \"amount > 1000000\" }\n",
    ];

    private const COMPANY = ['slug' => 's', 'name' => 'Firma', 'district' => 'HA', 'branchCodes' => ['CT-1', 7], 'listedOn' => '2026-01-01'];

    /** The body sees `$events()`, every stored event in the order of the store, and `$ask()`, a call told by status and code. */
    private const ROUTES = self::KIT . <<<'PHP'
    use App\Shared\EventStore\DomainEvent;
    use App\Shared\EventStore\EventStore;
    use function Kit\call;
    $events = static fn (): array => array_map(static fn (StoredEvent $e): array => ['subject' => $e->subject, 'type' => $e->type, 'data' => $e->payload, 'correlation' => $e->correlationId], events());
    $ask = static function (string $path, mixed $body, array $headers = []): array {
        $answer = post($path, $body, $headers);

        return [$answer['status'], $answer['body']['details']['errorCode'] ?? null];
    };
    boot();
    started();

    PHP;

    // blueprint-test: R3-1.unsafe-create-id-never-reaches-the-store
    // blueprint-test: R4-3.invalid-id-message-names-the-alphabet
    #[DataProvider('targets')]
    public function testAnUnsafeIdOfACreateIsRefusedBeforeTheStore(string $target): void
    {
        $refused = null;
        self::withApp($target, static function (App $app) use (&$refused): void {
            $app->ask(self::KIT . "boot();\nstarted();\n");
            $refused = $app->ask(<<<'PHP'
            return array_map(static function (string $id): array {
                $answer = Kit\post('/listing/list-company', ['id' => $id, 'name' => 'Firma', 'email' => 'firma@example.org']);

                return [$answer['status'], $answer['body']];
            }, $input);
            PHP, ['a.1', 'a~1', '..', 'a:1'], ['DATABASE_URL' => 'postgresql://app:app@127.0.0.1:1/app', 'ESDB_URL' => 'http://127.0.0.1:1']);
        }, 'external-systems');
        // no event store answers here, so a call to one would be a 503
        $invalid = [400, ['error' => 'INVALID_INPUT', 'message' => 'The id may only hold ASCII letters, digits, underscore and hyphen', 'details' => ['errorCode' => 'INVALID_ID']]];
        self::assertSame([$invalid, $invalid, $invalid, $invalid], $refused);

        $stored = $this->routes($target, "return post('/listing/list-company', ['id' => 'A-b_9', 'name' => 'Firma', 'email' => 'firma@example.org']);");
        self::assertSame([200, ['id' => 'A-b_9']], [$stored['status'], $stored['body']]);
    }

    // blueprint-test: R11-34.id-has-a-maximum
    #[DataProvider('targets')]
    public function testAnIdOfACreateFromOutsideHasAMaximum(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        started();
        $list = static function (string $id): array {
            $answer = post('/listing/list-company', ['id' => $id, 'name' => 'Firma', 'email' => 'firma@example.org']);

            return [$answer['status'], $answer['body']['message'] ?? null, $answer['body']['details']['errorCode'] ?? null];
        };
        $seen = [$list(str_repeat('b', 200)), $list(str_repeat('a', 201)), $list(str_repeat('/', 201))];
        // a reaction passes on an id from before the limit
        Kit\commands()->route('storefront.company.list-company', App\Shared\Http\Payload::of(['id' => str_repeat('c', 300), 'name' => 'Firma', 'email' => 'a@x']), 'c');
        return [...$seen, array_map(static fn (StoredEvent $e): int => strlen($e->payload['id']), events())];
        PHP, example: 'external-systems');
        self::assertSame([
            [200, null, null],
            [400, 'The id may have at most 200 characters', 'INVALID_ID'],
            [400, 'The id may only hold ASCII letters, digits, underscore and hyphen', 'INVALID_ID'],
            [200, 300],
        ], $got);
    }

    // blueprint-test: R11-34.longer-id-of-before-still-works
    #[DataProvider('targets')]
    public function testAnAggregateWithALongerIdCanStillBeChanged(string $target): void
    {
        self::assertSame([200, [['library.fine.fine-charged', 306], ['library.fine.fine-paid', 306]]], self::inApp($target, <<<'PHP'
        boot();
        started();
        $id = str_repeat('o', 300);
        append('/fine/' . $id, 'library.fine.fine-charged', ['id' => $id, 'loanId' => 'l1', 'readerId' => 'r1', 'amount' => 200]);
        $status = post('/fines/pay-fine', ['id' => $id, 'paidOn' => '2026-01-01'])['status'];
        return [$status, array_map(static fn (StoredEvent $e): array => [$e->type, strlen($e->subject)], events())];
        PHP));
    }

    // blueprint-test: R3-1.unsafe-mutate-id-is-an-unknown-subject
    // blueprint-test: R4-2.wrong-typed-id-on-a-mutate-is-an-unknown-subject
    #[DataProvider('targets')]
    public function testAnUnsafeIdOfAMutateIsAnUnknownSubject(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $answers = [];
        foreach ([['id' => 'a.1'], ['id' => 7], ['id' => null], [], ['id' => 'gone-1'], ['id' => '']] as $id) {
            $answers[] = $ask('/orders/pay-order', $id + ['paidAmount' => 5]);
        }
        return [$answers, $events()];
        PHP, 'orders');
        $unknown = [409, 'ILLEGAL_TRANSITION'];
        self::assertSame([[$unknown, $unknown, $unknown, [400, 'INVALID_INPUT'], $unknown, $unknown], []], $got);
    }

    // blueprint-test: R4-2.wrong-typed-id-on-a-create-is-invalid-id
    #[DataProvider('targets')]
    public function testAnIdThatIsNoTextIsInvalid(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $answers = [];
        foreach ([7, true, ['x' => 1], null, ''] as $id) {
            $answers[] = $ask('/listing/list-company', ['id' => $id, 'name' => 'Firma', 'email' => 'f@example.org']);
        }
        return [$answers, $events()];
        PHP);
        self::assertSame([array_fill(0, 5, [400, 'INVALID_ID']), []], $got);
    }

    // blueprint-test: R4-2.absent-required-id-names-its-field
    // blueprint-test: R4-5.field-issues-name-their-path
    #[DataProvider('targets')]
    public function testEveryFieldThatIsMissingOrMistypedIsNamed(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $answers = [];
        foreach ([
            ['name' => 'Firma', 'email' => 'f@example.org'],
            ['id' => 'm-1', 'email' => 'f@example.org'],
            new stdClass(),
            ['id' => 'w-1', 'name' => 7, 'email' => 'f@example.org'],
            ['id' => 'w-2', 'name' => null, 'email' => 'f@example.org'],
            [1],
        ] as $body) {
            $answer = post('/listing/list-company', $body);
            $answers[] = [$answer['status'], $answer['body']['error'], $answer['body']['details']['errorCode'], array_column($answer['body']['details']['issues'], 'path')];
        }
        return [$answers, $events()];
        PHP);
        $refused = static fn (array ...$paths): array => [400, 'INVALID_INPUT', 'INVALID_INPUT', $paths];
        self::assertSame([[
            $refused(['data', 'id']),
            $refused(['data', 'name']),
            $refused(['data', 'id'], ['data', 'name'], ['data', 'email']),
            $refused(['data', 'name']),
            $refused(['data', 'name']),
            $refused(['data']),
        ], []], $got);
    }

    // blueprint-test: R4-2.absent-optional-id-is-minted
    #[DataProvider('targets')]
    public function testAnAbsentOptionalIdIsMinted(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $minted = post('/listing/list-company', ['name' => 'Firma', 'email' => 'f@example.org']);
        return [$minted['status'], $minted['body']['id'] ?? $minted, $ask('/listing/list-company', ['id' => null, 'name' => 'Firma', 'email' => 'f@example.org']), $events()];
        PHP, edits: self::OPTIONAL_ID);
        self::assertSame(200, $got[0], json_encode($got));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $got[1]);
        self::assertSame([400, 'INVALID_ID'], $got[2]);
        self::assertSame(['/company/' . $got[1]], array_column($got[3], 'subject'));
    }

    // blueprint-test: R4-5.empty-or-non-json-body-is-invalid-body
    #[DataProvider('targets')]
    public function testABodyThatIsNotJsonIsAnInvalidBody(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        return [array_map(static fn (string $body): array => [($a = post('/listing/list-company', $body))['status'], $a['body']['error'], $a['body']['details']], ['', 'firm(']), $events()];
        PHP);
        $invalid = [400, 'INVALID_INPUT', ['errorCode' => 'INVALID_BODY']];
        self::assertSame([[$invalid, $invalid], []], $got);
    }

    // blueprint-test: R7-4.nul-in-a-text-is-refused-before-the-store
    #[DataProvider('targets')]
    public function testATextWithANulCharacterIsRefused(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $body = ['id' => 'n-1', 'name' => 'Firma', 'email' => 'f@example.org'];
        $answers = [];
        foreach ([['name' => "Fir\0ma"], ['branchCodes' => ['CT-1', "a\0b"]], ['extra' => [["a\0b" => 1]]]] as $with) {
            $answers[] = [($a = post('/listing/list-company', $with + $body))['status'], $a['body']['error'], $a['body']['details']['errorCode']];
        }
        $answers[] = $ask('/listing/list-company', '{"id":"n-1","name":"F","email":"e","extra":{"\u0000a":1}}');
        return [$answers, $events()];
        PHP);
        $invalid = [400, 'INVALID_INPUT', 'INVALID_INPUT'];
        self::assertSame([[$invalid, $invalid, $invalid, [400, 'INVALID_INPUT']], []], $got);
    }

    // blueprint-test: R8-8.deep-body-is-invalid-input
    #[DataProvider('targets')]
    public function testABodyNestedTooDeepIsRefused(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $lists = static fn (int $n): string => str_repeat('[', $n) . str_repeat(']', $n);
        $extra = static fn (int $n): string => '{"id":"d-' . $n . '","name":"Firma","email":"f@example.org","extra":' . $lists($n - 1) . '}';
        $bodies = [$extra(100), $extra(101), $extra(50_000), '{"id":' . $lists(50_000) . ',"name":"Firma","email":"f@example.org"}', $lists(50_000)];
        return [array_map(static fn (string $body): array => $ask('/listing/list-company', $body), $bodies), count($events())];
        PHP);
        $deep = [400, 'INVALID_INPUT'];
        self::assertSame([[[200, null], $deep, $deep, $deep, $deep], 1], $got);
    }

    // blueprint-test: R4-6.correlation-header-order
    // blueprint-test: R4-6.http-command-events-keep-the-correlation
    #[DataProvider('targets')]
    public function testACommandKeepsTheCorrelationIdOfItsRequest(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $answers = [];
        foreach ([['x-correlation-id' => 'a', 'x-request-id' => 'b', 'request-id' => 'c'], ['x-request-id' => 'b', 'request-id' => 'c'], ['request-id' => 'c'], []] as $n => $headers) {
            $answers[] = post('/listing/list-company', ['id' => 'c-' . $n, 'name' => 'Firma', 'email' => 'f@example.org'], $headers)['headers']['x-correlation-id'][0] ?? null;
        }
        return [$answers, array_column($events(), 'correlation')];
        PHP);
        self::assertSame(['a', 'b', 'c'], array_slice($got[0], 0, 3));
        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $got[0][3]);
        self::assertSame($got[0], $got[1]);
    }

    // blueprint-test: R4-6.webhook-command-carries-the-request-correlation
    #[DataProvider('targets')]
    public function testACommandOfAWebhookKeepsItsCorrelationId(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        putenv('PSP_WEBHOOK_SECRET=s');
        $body = '{"paymentId":"p-1","amount":5}';
        $answer = post('/hooks/psp/payment-settled', $body, ['x-correlation-id' => 'hook-1', 'x-signature' => hash_hmac('sha256', $body, 's')]);
        return [$answer['status'], array_column($events(), 'correlation'), $answer['body']];
        PHP);
        self::assertSame([200, ['hook-1']], array_slice($got, 0, 2), json_encode($got));
    }

    // blueprint-test: S3-write.event-that-breaks-its-schema-is-not-stored
    #[DataProvider('targets')]
    public function testAnEventItsReadersWouldRefuseIsNotStored(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $data = $input;
        $inside = null;
        try {
            (new App\Shared\EventStore\Write(store()))->create('/company/s-1', static fn (): array => [new DomainEvent($data['type'], $data['data'])], 'c', null);
        } catch (Throwable $e) {
            [$status, $body] = App\Shared\Errors::toHttp($e);
            $inside = [$status, $body['error'], $body['details']['errorCode'], str_contains($body['message'], 'branchCodes[1]')];
        }
        return [$inside, $ask('/listing/list-company', $data['data'])[0], $events()];
        PHP, 'directory', input: ['type' => 'directory.company.listed', 'data' => ['id' => 's-1'] + self::COMPANY]);
        self::assertSame([[400, 'INVALID_INPUT', 'SCHEMA_MISMATCH', true], 400, []], $got);
    }

    // blueprint-test: S2-errors.unexpected-error-is-the-fixed-500
    #[DataProvider('targets')]
    public function testAnUnexpectedErrorSaysNothingOfItsCause(string $target): void
    {
        $broken = <<<'PHP'
        <?php
        namespace App\Listing\Api;
        #[\Symfony\Component\HttpKernel\Attribute\AsController]
        final class BrokenController
        {
            #[\Symfony\Component\Routing\Attribute\Route('/broken', methods: ['GET'])]
            public function broken(): never
            {
                throw new \RuntimeException('secret-text');
            }
        }
        PHP;
        $got = self::inApp($target, <<<'PHP'
        boot();
        ini_set('log_errors', '1');
        ini_set('error_log', __DIR__ . '/errors.log');
        $response = Kit\kernel()->handle(Symfony\Component\HttpFoundation\Request::create('/broken'));
        return [$response->getStatusCode(), $response->getContent(), file(__DIR__ . '/errors.log')];
        PHP, example: 'external-systems', files: ['src/Listing/Api/BrokenController.php' => $broken]);
        self::assertSame([500, '{"error":"INTERNAL_SERVER_ERROR","message":"Internal server error","details":{"errorCode":"INTERNAL_SERVER_ERROR"}}'], array_slice($got, 0, 2));
        $critical = array_filter($got[2], static fn (string $line): bool => str_contains($line, 'secret-text'));
        self::assertCount(1, $critical, implode('', $got[2]));
        self::assertStringContainsStringIgnoringCase('critical', implode('', $critical));
    }

    // blueprint-test: P1002-5.appends-carry-their-precondition
    #[DataProvider('targets')]
    public function testAnAppendHoldsOnlyWhileItsPreconditionDoes(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        use App\Shared\EventStore\BoundaryCondition;
        $renewals = static fn (string $loan, int $read): BoundaryCondition => new BoundaryCondition([['type' => 'library.loan.loan-renewed', 'data' => ['id' => $loan]]], $read, 'at-most-two-renewals');
        $read = store()->head();
        append('/loan/l1', 'library.loan.loan-renewed', ['id' => 'l1']);
        append('/row/1');
        $first = (string) iterator_to_array(store()->load('/row/1'), false)[0]->id;
        append('/row/1');
        $lost = static function (Closure $append): array {
            try {
                $append();
            } catch (Throwable $e) {
                return [$e::class, $e->getMessage()];
            }

            return ['stored', ''];
        };
        $new = [new DomainEvent('test.row.a', ['n' => 3])];
        return [
            $lost(static fn () => store()->append('/row/1', $new, 'c', EventStore::POPULATED, null, $first)),
            $lost(static fn () => store()->append('/row/1', $new, 'c', EventStore::PRISTINE)),
            $lost(static fn () => store()->append('/row/2', $new, 'c', EventStore::PRISTINE, $renewals('l1', $read))),
            $lost(static fn () => store()->append('/row/2', $new, 'c', EventStore::PRISTINE, $renewals('l2', $read))),
            count($events()),
        ];
        PHP, 'library');
        self::assertSame(['App\Shared\ConcurrencyViolation', 'App\Shared\SubjectNotPristine', 'App\Shared\ConcurrencyViolation'], [$got[0][0], $got[1][0], $got[2][0]], json_encode($got));
        self::assertStringContainsString('/row/1', $got[0][1]);
        self::assertStringContainsString('/row/1', $got[1][1]);
        self::assertMatchesRegularExpression($target === App::POSTGRES ? '/at-most-two-renewals/' : '/isEventQlQueryTrue/', $got[2][1]);
        // the same two preconditions on an instance nothing moved
        self::assertSame('stored', $got[3][0], json_encode($got));
        self::assertSame(4, $got[4]);
    }

    // blueprint-test: P1002-5.lost-race-decides-again
    #[DataProvider('targets')]
    public function testALostRaceIsDecidedAgain(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $id = post('/orders/place-order', ['customerName' => 'A', 'total' => 5])['body']['id'];
        post('/orders/pay-order', ['id' => $id, 'paidAmount' => 5]);
        $GLOBALS['rival'] = static function (int $attempt) use ($id): void {
            $attempt === 1 && append('/order/' . $id, 'orders.order.order-shipped', ['id' => $id, 'status' => 'shipped']);
        };
        $answer = post('/orders/ship-order', ['id' => $id]);
        return [$answer['status'], $answer['body']['details']['errorCode'] ?? null, $answer['body']['message'] ?? null, array_count_values(array_column($events(), 'type'))['orders.order.order-shipped']];
        PHP, 'orders', rival: ['src/Orders/Application/OrderService.php', 'OrderState', 'Order::decideShipOrder']);
        self::assertSame([409, 'ILLEGAL_TRANSITION', 'ship-order is not allowed while "shipped"', 1], $got);
    }

    // blueprint-test: P1002-5.three-lost-races-answer-conflict
    #[DataProvider('targets')]
    public function testThreeLostRacesAreAConflict(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        append('/copy/c1', 'library.copy.copy-added', ['id' => 'c1', 'status' => 'available']);
        $at = [];
        $GLOBALS['rival'] = static function () use (&$at): void {
            $began = hrtime(true);
            append('/copy/c1', 'library.copy.copy-shelved', ['id' => 'c1', 'status' => 'available']);
            $at[] = [$began, hrtime(true)];
        };
        $answer = post('/circulation/withdraw-copy', ['id' => 'c1', 'reason' => 'worn']);
        $pauses = array_map(static fn (int $n): float => ($at[$n + 1][0] - $at[$n][1]) / 1e6, array_keys(array_slice($at, 1)));
        return [$answer['status'], $answer['body']['message'] ?? null, $answer['body']['details'] ?? null, count($at), $pauses, array_column($events(), 'type')];
        PHP, 'library', rival: ['src/Circulation/Application/CopyService.php', 'CopyState', 'Copy::decideWithdrawCopy']);
        self::assertSame([409, 'withdraw-copy lost 3 concurrent writes', ['errorCode' => 'CONCURRENCY_CONFLICT', 'command' => 'withdraw-copy'], 3], array_slice($got, 0, 4));
        self::assertGreaterThanOrEqual(5, $got[4][0]);
        self::assertGreaterThanOrEqual(10, $got[4][1]);
        self::assertNotContains('library.copy.copy-withdrawn', $got[5]);
    }

    // blueprint-test: R8-17.create-under-admits-is-accepted
    #[DataProvider('targets')]
    public function testACreateUnderAdmitsIsNotChecked(string $target): void
    {
        $got = $this->routes($target, <<<'PHP'
        $answer = post('/fines/charge-fine', $input);
        return [$answer['status'], array_column($events(), 'type'), $answer['body']];
        PHP, 'library', [self::CHARGE_UNDER_ADMITS], input: ['loanId' => 'l1', 'readerId' => 'r1', 'amount' => 200]);
        self::assertSame([200, ['library.fine.fine-charged']], array_slice($got, 0, 2), json_encode($got));
    }

    /**
     * @param list<array{file: string, from: string, to: string}> $edits in the model
     * @param array{0: string, 1: string, 2: string}|null $rival runs `$GLOBALS['rival']` before this decision of a service
     */
    private function routes(string $target, string $body, string $example = 'external-systems', array $edits = [], mixed $input = null, ?array $rival = null): mixed
    {
        $files = App::files($example, $target, $edits);
        if ($rival !== null) {
            [$file, $state, $decider] = $rival;
            $from = 'static fn (' . $state . ' $state): array => ' . $decider . '($state, $command)';
            self::assertStringContainsString($from, $files[$file]);
            $files[$file] = str_replace($from, 'static function (' . $state . ' $state) use ($command): array { static $n = 0; ($GLOBALS[\'rival\'])(++$n); return ' . $decider . '($state, $command); }', $files[$file]);
        }
        $stores = Stores::fresh($target);
        try {
            return App::once($files, $target, self::ROUTES . $body, $input, $stores->env);
        } finally {
            $stores->drop();
        }
    }
}
