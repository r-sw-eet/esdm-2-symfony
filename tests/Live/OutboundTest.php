<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** Calls to and from external systems, on real stores and with a real HTTP receiver. */
final class OutboundTest extends LiveTestCase
{
    private const EXAMPLE = '0010-external-systems';
    private const NO_POSTBOX = [['file' => 'external-systems/outbound/postbox.yaml', 'drop' => true]];

    private const MAIL = <<<'PHP'
    define('ID', 'handler_send_welcome_mail_1');
    $receive = static fn (Closure $answer, int $port = 0) => env('POSTBOX_BASE_URL', standIn($answer, $port));
    $list = static fn (string $id): int => post('/listing/list-company', ['id' => $id, 'name' => 'Firma', 'email' => $id . '@example.org'])['status'];
    $state = static fn (string $state): array => until(static fn (): ?array => (status(ID)['state'] ?? null) === $state ? status(ID) : null, 60_000);
    $keys = static fn (): array => array_map(static fn (array $a): string => $a['headers']['idempotency-key'], asked());
    $lines = static fn (string $text): array => array_values(array_filter(Kit\printed(), static fn (string $l): bool => str_contains($l, $text)));
    /** Lists a company and waits for the halt; what the app told anybody must hold nothing of the event and no credential. */
    $halts = static function () use ($state): array {
        $pid = feed(ID);
        post('/listing/list-company', ['id' => 'a', 'name' => 'Secret Name', 'email' => 'a@example.org']);
        $halted = $state('halted');
        stop($pid);
        $told = implode("\n", [$halted['error'], ...Kit\printed(), ...logged()]);

        return [$halted['attempts'], preg_replace('/^.*CallFailed: /', '', $halted['error']), array_values(array_filter(['Secret', 'top-secret', 'a@example.org'], static fn (string $t): bool => str_contains($told, $t)))];
    };
    $call = static function (string $base, string $path = '/x', array $params = [], int $times = 1): string|array {
        try {
            App\Shared\External\ExternalCall::send(['system' => 'shop', 'capability' => 'call', 'method' => 'POST', 'path' => $path, 'base' => $base, 'env' => 'SHOP_BASE_URL', 'auth' => null, 'times' => $times, 'backoff' => 0.0, 'log' => false], $params, []);

            return 'passed';
        } catch (App\Shared\External\CallFailed $e) {
            return [$e->getMessage(), Failure::isTransient($e)];
        }
    };
    $settle = static function (array $data): array {
        $raw = json_encode($data);

        return post('/hooks/psp/payment-settled', $raw, ['x-signature' => hash_hmac('sha256', $raw, 'it-secret')]);
    };
    env('POSTBOX_API_KEY', 'top-secret');
    env('PSP_WEBHOOK_SECRET', 'it-secret');
    boot();
    started();

    PHP;

    private const POSTBOX = 'external-systems/outbound/postbox.yaml';
    private const MODEL = 'model/storefront.esdm.yaml';
    private const HOLE = [
        ['file' => self::POSTBOX, 'from' => 'path: /smtp/email', 'to' => 'path: /smtp/{list}/mails'],
        ['file' => self::POSTBOX, 'from' => "    body:\n", 'to' => "    params:\n      list: { type: string, from: event.name }\n    body:\n"],
    ];

    // blueprint-test: R4-4.cut-off-answer-retries-one-key-and-halts
    #[DataProvider('targets')]
    public function testA2xxWhoseBodyIsCutOffIsTriedAgainUnderOneKeyAndHalts(string $target): void
    {
        $got = self::mail($target, <<<'PHP'
        $receive(static function (Wire $wire): void {
            if (is_file(Kit\notes() . '.whole')) {
                $wire->send(201, '{}');

                return;
            }
            // the bytes of the answer arrive before the reset
            $wire->write("HTTP/1.1 201 Created\r\ncontent-length: 40\r\n\r\n{\"trunca");
            usleep(50_000);
            $wire->reset();
        });
        $pid = feed(ID);
        $list('a');
        $halted = $state('halted');
        $first = $keys();
        $event = events()[0]->id;
        touch(Kit\notes() . '.whole');
        App\Shared\Subscription\Registry::skip(stored(), ID, $event);
        $state('running');
        $list('b');
        settled(ID);
        stop($pid);
        $second = events()[1]->id;
        return ['attempts' => $halted['attempts'], 'error' => $halted['error'], 'tried' => count($first) >= 3, 'first' => array_values(array_unique($first)) === [ID . ':' . $event . ':0'],
            'after' => status(ID)['state'], 'later' => array_slice($keys(), count($first)) === [ID . ':' . $second . ':0']];
        PHP);
        self::assertStringEndsWith('POST /smtp/email: broken-answer', $got['error']);
        unset($got['error']);
        self::assertSame(['attempts' => 3, 'tried' => true, 'first' => true, 'after' => 'running', 'later' => true], $got);
    }

    // blueprint-test: R4-4.cut-off-error-answer-counts
    #[DataProvider('targets')]
    public function testAnErrorAnswerThatIsCutOffCounts(string $target): void
    {
        self::assertSame([3, true], self::mail($target, <<<'PHP'
        $receive(static function (Wire $wire): void {
            $wire->write("HTTP/1.1 500 Broken\r\ncontent-length: 40\r\n\r\n{\"trunca");
            usleep(50_000);
            $wire->reset();
        });
        $pid = feed(ID);
        $list('a');
        $attempts = $state('halted')['attempts'];
        stop($pid);
        return [$attempts, count(asked()) >= 3];
        PHP));
    }

    // blueprint-test: R4-4.no-answer-is-transient
    #[DataProvider('targets')]
    public function testAReceiverThatRefusesTheConnectionNeverCounts(string $target): void
    {
        self::assertSame([['retrying 0'], 1, 'running'], self::mail($target, <<<'PHP'
        $port = freePort();
        env('POSTBOX_BASE_URL', 'http://127.0.0.1:' . $port);
        $pid = feed(ID);
        $list('a');
        $state('retrying');
        $states = [];
        // longer than a failure that counts would need to halt
        for ($i = 0; $i < 80; $i++) {
            $status = status(ID);
            $states[$status['state'] . ' ' . $status['attempts']] = true;
            usleep(100_000);
        }
        standIn(static fn (Wire $wire) => $wire->send(201, '{}'), $port);
        settled(ID, 60_000);
        $after = $state('running')['state'];
        stop($pid);
        return [array_keys($states), count(asked()), $after];
        PHP));
    }

    // blueprint-test: P0010.slow-answer-ends-after-10-seconds
    #[DataProvider('targets')]
    public function testAnAnswerThatTricklesInEndsAfterTenSecondsAndFails(string $target): void
    {
        $got = self::mail($target, <<<'PHP'
        $receive(static function (Wire $wire): void {
            $wire->write("HTTP/1.1 201 Created\r\ncontent-length: 1000\r\n\r\n");
            while (true) {
                sleep(1);
                $wire->write('x');
                note('sent');
            }
        });
        $from = microtime(true);
        try {
            (new App\External\PostboxClient())->sendTransactionalTemplate(['email' => 'a@x']);
        } catch (App\Shared\External\CallFailed $e) {
            return [microtime(true) - $from, count(noted()) >= 8, $e->getMessage(), App\Shared\Subscription\Failure::isTransient($e)];
        }
        PHP);
        self::assertGreaterThanOrEqual(9.9, $got[0]);
        self::assertLessThanOrEqual(12, $got[0]);
        self::assertSame('postbox.send-transactional-template POST /smtp/email: broken-answer', $got[2]);
        self::assertSame([true, false], [$got[1], $got[3]]);
    }

    // blueprint-test: P0010.answer-after-6-seconds-is-one-call
    #[DataProvider('targets')]
    public function testAnAnswerAfterSixSecondsIsOneCall(string $target): void
    {
        self::assertSame([1, 'running'], self::mail($target, <<<'PHP'
        $receive(static function (Wire $wire): void {
            sleep(6);
            $wire->send(201, '{}');
        });
        $pid = feed(ID);
        $list('a');
        settled(ID);
        usleep(1_500_000);
        stop($pid);
        return [count(asked()), status(ID)['state']];
        PHP));
    }

    // blueprint-test: P0010.unwired-capability-fails-by-name
    #[DataProvider('targets')]
    public function testACapabilityWithoutACallFailsByItsName(string $target): void
    {
        $got = self::mail($target, <<<'PHP'
        try {
            (new App\External\PostboxClient())->sendTransactionalTemplate(['email' => 'a@x']);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        PHP, self::NO_POSTBOX);
        self::assertSame('postbox.send-transactional-template is not wired: declare a call in external-systems/outbound/postbox.yaml', $got);
    }

    // blueprint-test: R7-11.unwired-handler-halts
    #[DataProvider('targets')]
    public function testAHandlerWhoseCallIsNotWiredHaltsAndIsNamedByHealth(string $target): void
    {
        $got = self::mail($target, <<<'PHP'
        $before = stored()->load(ID);
        $pid = feed(ID);
        $list('a');
        $halted = $state('halted');
        usleep(300_000);
        stop($pid);
        $health = get('/health');
        return [$halted['attempts'], $halted['error'], stored()->load(ID) === $before, $health['status'], $health['body']['status']['subscriptions'], array_column($health['body']['haltedSubscriptions'], 'id')];
        PHP, self::NO_POSTBOX);
        self::assertStringContainsString('postbox.send-transactional-template', $got[1]);
        unset($got[1]);
        self::assertSame([3, true, 200, 'HALTED', ['handler_send_welcome_mail_1']], array_values($got));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function guarantees(): iterable
    {
        foreach (App::TARGETS as $target) {
            yield $target . ' at-most-once' => [$target, 'at-most-once'];
            yield $target . ' at-least-once' => [$target, 'at-least-once'];
        }
    }

    // blueprint-test: P1002-16.at-most-once-follows-the-rule
    #[DataProvider('guarantees')]
    public function testAHandlerHaltsAtTheThirdFailureWhateverItsGuarantee(string $target, string $guarantee): void
    {
        self::assertSame([3, 6], self::mail($target, <<<'PHP'
        $receive(static fn (Wire $wire) => $wire->send(500, 'broken'));
        $pid = feed(ID);
        $list('a');
        $attempts = $state('halted')['attempts'];
        stop($pid);
        return [$attempts, count(asked())];
        PHP, $guarantee === 'at-most-once' ? [] : [['file' => 'model/storefront.esdm.yaml', 'from' => 'deliveryGuarantee: at-most-once', 'to' => 'deliveryGuarantee: ' . $guarantee]]));
    }

    // blueprint-test: R7-11.inbound-mutate-answers-the-id
    #[DataProvider('targets')]
    public function testAnInboundRouteOntoAMutateAnswersTheId(string $target): void
    {
        $lifecycle = "its stream.\nmetadata:\n  annotations:\n    esdm-extensions.io/lifecycle: ";
        self::assertSame([200, ['id' => 'p1'], [['/payment/p1', 1], ['/payment/p1', 5]]], self::mail($target, <<<'PHP'
        env('PSP_WEBHOOK_SECRET', 'it-secret');
        append('/payment/p1', 'storefront.payment.settled', ['id' => 'p1', 'amount' => 1]);
        $body = json_encode(['paymentId' => 'p1', 'amount' => 5]);
        $answer = post('/hooks/psp/payment-settled', $body, ['x-signature' => hash_hmac('sha256', $body, 'it-secret')]);
        return [$answer['status'], $answer['body'], array_map(static fn (StoredEvent $e): array => [$e->subject, $e->payload['amount']], events('storefront.payment.settled'))];
        PHP, [['file' => 'model/storefront.esdm.yaml', 'from' => $lifecycle . 'create', 'to' => $lifecycle . 'mutate']]));
    }

    // blueprint-test: R11-7.overloaded-receiver-is-transient
    #[DataProvider('targets')]
    public function testAReceiverThatIsOverloadedNeverCounts(string $target): void
    {
        self::assertSame([['retrying 0'], [true, 1], 'running'], self::mail($target, <<<'PHP'
        $receive(static function (Wire $wire): void {
            $n = nth('asked');
            if ($n > 12) {
                $wire->send(201, '{}');
            } elseif ($n % 4 === 1) {
                $wire->write("HTTP/1.1 429 Slow\r\ncontent-length: 40\r\n\r\n{\"trunca");
                usleep(50_000);
                $wire->reset();
            } else {
                $wire->send([0 => 504, 2 => 502, 3 => 503][$n % 4], 'later');
            }
        });
        $pid = feed(ID);
        $list('a');
        $states = [];
        until(static function () use (&$states): bool {
            $status = status(ID);
            if ($status['state'] !== 'running') {
                $states[$status['state'] . ' ' . $status['attempts']] = true;
            }

            return count(asked()) > 12;
        }, 110_000);
        settled(ID);
        $after = $state('running')['state'];
        stop($pid);
        return [array_keys($states), [count(asked()) === 13, count(array_unique($keys()))], $after];
        PHP));
    }

    // blueprint-test: R11-7.counting-answer-makes-the-call-count
    #[DataProvider('targets')]
    public function testOneAnswerThatCountsMakesTheCallCount(string $target): void
    {
        self::assertSame([['shop.call POST /x: HTTP 503', false], ['shop.call POST /x: HTTP 301', false], ['shop.call POST /x: HTTP 503', true]], self::mail($target, <<<'PHP'
        $seen = [];
        foreach ([[500, 503, 503], [503, 503, 301], [503, 503, 503]] as $n => $answers) {
            $seen[] = $call(standIn(static fn (Wire $wire) => $wire->send($answers[nth('run' . $n) - 1], '')), times: 3);
        }
        return $seen;
        PHP));
    }

    // blueprint-test: R11-24.call-without-its-key-is-not-sent
    #[DataProvider('targets')]
    public function testACallWithoutItsKeyOrItsAddressIsNotSent(string $target): void
    {
        $postbox = 'postbox.send-transactional-template POST /smtp/email: POSTBOX_API_KEY is not set';
        self::assertSame([[$postbox, $postbox, 'psp.create-charge POST /charges: PSP_BASE_URL is not set'], [3, $postbox, []], 0, 1], self::mail($target, <<<'PHP'
        $receive(static fn (Wire $wire) => $wire->send(201, '{}'));
        env('PSP_API_KEY', 'k');
        $said = static function (Closure $do): ?string {
            try {
                $do();
            } catch (App\Shared\External\CallFailed $e) {
                return $e->getMessage();
            }

            return null;
        };
        $mail = static fn () => (new App\External\PostboxClient())->sendTransactionalTemplate(['email' => 'a@x']);
        putenv('POSTBOX_API_KEY');
        $errors = [$said($mail)];
        env('POSTBOX_API_KEY', '');
        $errors[] = $said($mail);
        putenv('PSP_BASE_URL');
        $errors[] = $said(static fn () => (new App\External\PspClient())->createCharge([], ['amount' => 5]));
        $halted = $halts();
        $before = count(asked());
        env('POSTBOX_API_KEY', 'top-secret');
        $pid = feed(ID);
        App\Shared\Subscription\Registry::retry(stored(), ID);
        settled(ID);
        stop($pid);
        return [$errors, $halted, $before, count(asked())];
        PHP));
    }

    // blueprint-test: R10-5.redirect-is-not-followed
    #[DataProvider('targets')]
    public function testARedirectIsAnAnswerThatCounts(string $target): void
    {
        $got = self::mail($target, <<<'PHP'
        $other = standIn(static function (Wire $wire): void {
            note('caught');
            $wire->send(200, '{}');
        });
        $single = [];
        foreach ([301, 302, 303, 307, 308] as $status) {
            $single[] = $call(standIn(static fn (Wire $wire) => $wire->send($status, '{}', ['location' => $other . '/caught'])));
        }
        $receive(static fn (Wire $wire) => $wire->send(308, '{}', ['location' => $other . '/caught']));
        return [$single, $halts(), noted()];
        PHP);
        self::assertSame([
            array_map(static fn (int $status): array => ['shop.call POST /x: HTTP ' . $status, false], [301, 302, 303, 307, 308]),
            [3, 'postbox.send-transactional-template POST /smtp/email: HTTP 308', []],
            [],
        ], $got);
    }

    // blueprint-test: R10-6.failed-call-names-one-word
    #[DataProvider('targets')]
    public function testTheErrorOfAFailedCallHasOneWordAndNothingOfTheEvent(string $target): void
    {
        $got = self::mail($target, <<<'PHP'
        $bases = [
            'refused' => 'http://127.0.0.1:' . freePort(),
            'dns' => 'http://no-such-host.invalid',
            'tls' => str_replace('http:', 'https:', standIn(static fn (Wire $wire) => $wire->send(200, '{}'))),
            'reset' => standIn(static fn (Wire $wire) => $wire->reset()),
            'broken-answer' => standIn(static function (Wire $wire): void {
                $wire->write("HTTP/1.1 201 Created\r\ncontent-length: 40\r\n\r\n{\"trunca");
                usleep(50_000);
                $wire->reset();
            }),
            'HTTP 500' => standIn(static fn (Wire $wire) => $wire->send(500, '')),
        ];
        $words = array_map(static fn (string $base): array => $call($base, '/x/{id}', ['id' => 'Secret']), $bases);
        env('POSTBOX_BASE_URL', $bases['HTTP 500']);
        return [$words, $halts()];
        PHP, self::HOLE);
        $words = [];
        foreach (['refused', 'dns', 'tls', 'reset', 'broken-answer', 'HTTP 500'] as $n => $word) {
            $words[$word] = ['shop.call POST /x/{id}: ' . $word, $n < 4];
        }
        self::assertSame([$words, [3, 'postbox.send-transactional-template POST /smtp/{list}/mails: HTTP 500', []]], $got);
    }

    // blueprint-test: R9-9.path-value-is-one-segment
    #[DataProvider('targets')]
    public function testAValueInThePathOfACallIsOneSegment(string $target): void
    {
        self::assertSame(['/smtp/a%2Fb%3Fc%3D1%23d%20%C3%BC%25/mails'], self::mail($target, <<<'PHP'
        $receive(static fn (Wire $wire) => $wire->send(201, '{}'));
        post('/listing/list-company', ['id' => 'a', 'name' => 'a/b?c=1#d ü%', 'email' => 'a@x']);
        $pid = feed(ID);
        settled(ID);
        stop($pid);
        return array_column(asked(), 'path');
        PHP, self::HOLE));
    }

    // blueprint-test: R9-9.path-value-that-leaves-the-path-counts
    #[DataProvider('targets')]
    public function testAValueThatWouldLeaveThePathIsNeverSentAndCounts(string $target): void
    {
        self::assertSame([['halted', 3], ['halted', 3], ['halted', 3], 0], self::mail($target, <<<'PHP'
        $receive(static fn (Wire $wire) => $wire->send(201, '{}'));
        $pid = feed(ID);
        $seen = [];
        foreach (['', '.', '..'] as $n => $name) {
            post('/listing/list-company', ['id' => 'c' . $n, 'name' => $name, 'email' => 'a@x']);
            $halted = $state('halted');
            $seen[] = [$halted['state'], $halted['attempts']];
            $all = events();
            App\Shared\Subscription\Registry::skip(stored(), ID, end($all)->id);
            $state('running');
        }
        stop($pid);
        return [...$seen, count(asked())];
        PHP, self::HOLE));
    }

    private const LONG = <<<'PHP'
    $receive(static fn (Wire $wire) => $wire->send(201, ['note' => str_repeat('x', 5000), 'mail' => 'a@example.org']));
    $list('a');
    $pid = feed(ID);
    settled(ID);
    stop($pid);
    $told = implode("\n", Kit\printed());
    preg_match('/x{3,}/', $told, $answer);
    return [str_contains($told, '201'), str_contains($told, 'top-secret'), str_contains($told, 'a@example.org'), strlen($answer[0] ?? '')];
    PHP;

    // blueprint-test: R9-20.answer-is-not-logged
    #[DataProvider('targets')]
    public function testTheLogOfACallHasItsStatusAndNothingOfTheBodies(string $target): void
    {
        self::assertSame([true, false, false, 0], self::mail($target, self::LONG));
    }

    // blueprint-test: R9-20.logged-answer-is-cut
    #[DataProvider('targets')]
    public function testALoggedAnswerIsCut(string $target): void
    {
        self::assertSame([true, false, false, 2000 - strlen('{"note":"')], self::mail($target, self::LONG, [['file' => self::POSTBOX, 'from' => "    body:\n", 'to' => "    response: { log: true }\n    body:\n"]]));
    }

    // blueprint-test: R9-4.handler-constraint-stops-the-call
    #[DataProvider('targets')]
    public function testAnEventHandlerMakesNoCallForAnEventItsConstraintDoesNotHoldFor(string $target): void
    {
        self::assertSame([['b@example.org'], 1, 'running'], self::mail($target, <<<'PHP'
        $receive(static fn (Wire $wire) => $wire->send(201, '{}'));
        post('/listing/list-company', ['id' => 'a', 'name' => 'Firma', 'email' => '']);
        $list('b');
        $pid = feed(ID);
        settled(ID);
        stop($pid);
        return [array_map(static fn (array $a): string => json_decode($a['body'], true)['to'], asked()), count($lines('reachable')), status(ID)['state']];
        PHP, [['file' => self::MODEL, 'from' => "sideEffects:\n", 'to' => "metadata: { annotations: { esdm-extensions.io/lang: feel } }\nconstraints: [{ name: reachable, rule: email != \"\" }]\nsideEffects:\n"]]));
    }

    // blueprint-test: R10-3.webhook-values-are-checked
    #[DataProvider('targets')]
    public function testTheValuesOfAWebhookAreChecked(string $target): void
    {
        $amount = "    amount: { type: integer }\n  required: [id, amount]\npublishes";
        self::assertSame([[400, 'INVALID_INPUT'], 200, [1]], self::mail($target, <<<'PHP'
        $low = $settle(['paymentId' => 'p1', 'amount' => 0]);
        return [[$low['status'], $low['body']['details']['errorCode']], $settle(['paymentId' => 'p1', 'amount' => 1])['status'], array_map(static fn (StoredEvent $e): int => $e->payload['amount'], events('storefront.payment.settled'))];
        PHP, [['file' => self::MODEL, 'from' => $amount, 'to' => str_replace('integer }', 'integer, minimum: 1 }', $amount)]]));
    }

    private const PAYMENT_LIFECYCLE = "its stream.\nmetadata:\n  annotations:\n    esdm-extensions.io/lifecycle: ";

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function lifecycles(): iterable
    {
        foreach (App::TARGETS as $target) {
            yield $target . ' create' => [$target, 'create'];
            yield $target . ' mutate' => [$target, 'mutate'];
        }
    }

    // blueprint-test: R10-8.webhook-repeat-is-known-to-the-event-store
    #[DataProvider('lifecycles')]
    public function testAWebhookThatComesAgainWritesOnce(string $target, string $lifecycle): void
    {
        $edits = $lifecycle === 'create' ? [] : [['file' => self::MODEL, 'from' => self::PAYMENT_LIFECYCLE . 'create', 'to' => self::PAYMENT_LIFECYCLE . 'mutate']];
        self::assertSame([[200], [['id' => 'p1']], 1, 1], self::mail($target, <<<'PHP'
        $paid = static fn (): int => count(events('storefront.payment.settled')) - (int) ($input === 'mutate');
        if ($input === 'mutate') {
            append('/payment/p1', 'storefront.payment.settled', ['id' => 'p1', 'amount' => 1, 'status' => 'settled']);
        }
        $answers = together(array_fill(0, 8, static fn (): array => $settle(['paymentId' => 'p1', 'amount' => 5])));
        $parallel = $paid();
        // a crash between the event and the note: the read store knows nothing of the call
        foreach (database()->listCollectionNames() as $name) {
            if (str_contains($name, 'inbound')) {
                rows($name)->deleteMany([]);
            }
        }
        $answers[] = $settle(['paymentId' => 'p1', 'amount' => 5]);
        return [array_values(array_unique(array_column($answers, 'status'))), array_values(array_unique(array_column($answers, 'body'), SORT_REGULAR)), $parallel, $paid()];
        PHP, $edits, $lifecycle));
    }

    // blueprint-test: P1003.external-systems-have-one-shape
    #[DataProvider('targets')]
    public function testTheCatalogSaysWhatEachCapabilityIsWiredTo(string $target): void
    {
        $path = '/hooks/psp/payment-settled';
        $got = self::inApp($target, <<<'PHP'
        boot();
        env('DEV_CONSOLE', 'true');
        return get('/_dev/catalog')['body']['externalSystems'];
        PHP, example: 'external-systems');
        self::assertSame([
            [
                'name' => 'psp', 'direction' => 'bidirectional', 'category' => 'payment',
                'capabilities' => [['name' => 'create-charge', 'wired' => 'call', 'method' => 'POST', 'path' => '/charges'], ['name' => 'receive-payment-settled', 'wired' => 'route', 'method' => 'POST', 'path' => $path]],
                'routes' => [['capability' => 'receive-payment-settled', 'path' => $path, 'command' => 'settle-payment']],
            ],
            [
                'name' => 'postbox', 'direction' => 'outbound', 'category' => 'mail',
                'capabilities' => [['name' => 'send-transactional-template', 'wired' => 'call', 'method' => 'POST', 'path' => '/smtp/email']],
                'routes' => [],
            ],
        ], $got);
    }

    // blueprint-test: R9-10.catalog-has-the-shape-of-the-proposal
    #[DataProvider('targets')]
    public function testTheCatalogHasTheSearchPartOfAQueryTheRowKeyAndTheFirstFreeList(string $target): void
    {
        $got = self::inApp($target, <<<'PHP'
        boot();
        env('DEV_CONSOLE', 'true');
        ['queries' => $queries, 'readModels' => $readModels] = get('/_dev/catalog')['body']['contexts'][0];
        $identity = static fn (array $m): array => array_column(array_filter($m['columns'], static fn (array $c): bool => $c['identity']), 'name');
        return [$queries[0]['search'], $queries[1]['search']['settings'], array_map(static fn (array $m): array => [$m['listPath'], $identity($m)], $readModels), array_column($queries[0]['params'], null, 'name')['pageSize'] ?? null, $queries[0]['kind']];
        PHP, example: '0009-search-index');
        self::assertSame([
            [
                'fields' => [['name' => 'name', 'weight' => 3], ['name' => 'branchTitles', 'weight' => 1.5], ['name' => 'city', 'weight' => 1], ['name' => 'description', 'weight' => 1]],
                'settings' => ['search-prefix' => 3, 'search-typos' => [5, 9], 'search-second-spelling' => true, 'search-synonyms' => [], 'search-stemming' => 'off', 'search-prefixes' => null],
                'facets' => ['district', 'branchCodes'],
                'near' => true,
            ],
            ['search-prefix' => 4, 'search-typos' => [4, 8], 'search-second-spelling' => false, 'search-synonyms' => [['zerspanung', ['fraesen', 'drehen']]], 'search-stemming' => 'light', 'search-prefixes' => ['branchTitles']],
            [['/listing/find-companies', ['id']], ['/listing/find-companies-tuned', ['id']]],
            ['name' => 'pageSize', 'type' => 'integer', 'required' => false, 'default' => 15, 'maximum' => 50, 'enum' => null],
            'list',
        ], $got);
    }

    /** @param list<array<string, mixed>> $edits */
    private static function mail(string $target, string $body, array $edits = [], mixed $input = null): mixed
    {
        return self::inApp($target, self::MAIL . $body, $input, self::EXAMPLE, $edits);
    }
}
