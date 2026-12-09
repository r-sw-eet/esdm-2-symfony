<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use PHPUnit\Framework\Attributes\DataProvider;

/** The spans and metrics of a generated app, kept in memory. */
final class TelemetryTest extends LiveTestCase
{
    private const DIRECTORY = '0008-query-parameters';
    private const COMMAND = 'directory.company.list-company';
    private const QUERY = 'directory.listing.find-companies';

    private const TRACED = <<<'PHP'
    use App\Shared\Ops\Telemetry;
    use OpenTelemetry\SDK\Metrics\MeterProvider;
    use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as Metrics;
    use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
    use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter as Spans;
    use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
    use OpenTelemetry\SDK\Trace\TracerProvider;
    env('OTEL_SDK_DISABLED', 'false');
    boot();
    started();
    $kept = new Spans();
    $reader = new ExportingReader($exported = new Metrics());
    Telemetry::use(TracerProvider::builder()->addSpanProcessor(new SimpleSpanProcessor($kept))->build(), MeterProvider::builder()->addReader($reader)->build());
    $spans = static fn (?string $name = null): array => array_values(array_map(static fn ($s): array => [
        'name' => $s->getName(), 'kind' => ['INTERNAL', 'CLIENT', 'SERVER', 'PRODUCER', 'CONSUMER'][$s->getKind()] ?? '?',
        'error' => $s->getStatus()->getCode() === 'Error', 'attributes' => $s->getAttributes()->toArray(),
    ], array_filter($kept->getSpans(), static fn ($s): bool => $name === null || $s->getName() === $name)));
    $measured = static function () use ($reader, $exported): array {
        $reader->collect();
        $out = [];
        foreach ($exported->collect() as $metric) {
            $points = [];
            foreach ($metric->data->dataPoints as $p) {
                $points[] = ['labels' => $p->attributes->toArray(), 'value' => $p->value ?? $p->count];
            }
            usort($points, static fn (array $a, array $b): int => json_encode($a['labels']) <=> json_encode($b['labels']));
            $out[$metric->name] = ['unit' => $metric->unit, 'points' => $points];
        }
        ksort($out);
        return $out;
    };
    $company = static fn (string $slug, mixed $name = 'Firma'): array => ['slug' => $slug, 'name' => $name, 'district' => 'ML', 'branchCodes' => [], 'listedOn' => '2026-01-01'];

    PHP;

    private const SIX = self::TRACED . <<<'PHP'
    $answers = array_map(static fn (mixed $body): int => post('/listing/list-company', $body)['status'], [$company('a'), $company('b'), $company('c', 7), 'not json']);
    foreach (['page=two', 'district=ML'] as $query) {
        $answers[] = get('/listing/find-companies?' . $query)['status'];
    }

    PHP;

    // blueprint-test: R11-32.span-has-no-query
    #[DataProvider('targets')]
    public function testTheSpanOfARequestHasThePathWithoutTheQuery(string $target): void
    {
        $got = self::inApp($target, self::TRACED . <<<'PHP'
        get('/listing/find-companies?q=geheim&city=Hamm');
        get('/nothing?card=4711');
        return array_map(static fn (array $s): array => [$s['name'], $s['attributes']['http.target'], $s['attributes']['url.path'], preg_match('/geheim|Hamm|4711/', json_encode($s['attributes']))],
            array_values(array_filter($spans(), static fn (array $s): bool => $s['kind'] === 'SERVER')));
        PHP, example: '0009-search-index');
        self::assertSame(array_map(static fn (string $path): array => ['HTTP GET ' . $path, $path, $path, 0], ['/listing/find-companies', '/nothing']), $got);
    }

    // blueprint-test: R3-5.spans-are-the-contract
    #[DataProvider('targets')]
    public function testTheSpansAreThoseOfTheContract(string $target): void
    {
        [$answers, $spans] = self::inApp($target, self::SIX . 'return [$answers, $spans()];', example: self::DIRECTORY);
        $store = self::storeOf($target);
        self::assertSame([200, 200, 400, 400, 400, 400], $answers);
        $named = static fn (string $name): array => array_values(array_filter($spans, static fn (array $s): bool => $s['name'] === $name));
        self::assertEqualsCanonicalizing(
            ['HTTP GET /listing/find-companies', 'HTTP POST /listing/list-company', $store . '.writeEvents', 'router.route'],
            array_values(array_unique(array_column($spans, 'name'))),
        );
        $posts = $named('HTTP POST /listing/list-company');
        self::assertSame(
            [['SERVER', false, 200], ['SERVER', false, 200], ['SERVER', true, 400], ['SERVER', true, 400]],
            array_map(static fn (array $s): array => [$s['kind'], $s['error'], $s['attributes']['http.status_code']], $posts),
        );
        foreach ($posts as ['attributes' => $a]) {
            self::assertSame(['POST', '/listing/list-company'], [$a['http.method'], $a['url.path']]);
            self::assertIsString($a['http.target']);
            self::assertIsString($a['correlation_id']);
        }
        $routed = static fn (string $router, string $type, bool $error): array => ['INTERNAL', $error, $router, $type, 'nimbusRouter', 'route', true];
        self::assertSame(
            [
                $routed('commandRouter', self::COMMAND, false), $routed('commandRouter', self::COMMAND, false), $routed('commandRouter', self::COMMAND, true),
                $routed('queryRouter', self::QUERY, true), $routed('queryRouter', self::QUERY, true),
            ],
            array_map(static fn (array $s): array => [
                $s['kind'], $s['error'], $s['attributes']['messaging.router_name'], $s['attributes']['messaging.destination'],
                $s['attributes']['messaging.system'], $s['attributes']['messaging.operation'], is_string($s['attributes']['correlation_id']),
            ], $named('router.route')),
        );
        self::assertSame(
            array_fill(0, 2, ['CLIENT', false, $store, 'writeEvents']),
            array_map(static fn (array $s): array => [$s['kind'], $s['error'], $s['attributes']['db.system'], $s['attributes']['db.operation']], $named($store . '.writeEvents')),
        );
    }

    // blueprint-test: R3-5.metrics-are-the-contract
    #[DataProvider('targets')]
    public function testTheMetricsAreThoseOfTheContract(string $target): void
    {
        $got = self::inApp($target, self::SIX . 'return $measured();', example: self::DIRECTORY);
        $store = self::storeOf($target);
        self::assertEqualsCanonicalizing([
            $store . '_event_size_bytes', $store . '_operation_duration_seconds', $store . '_operation_total',
            'router_messages_routed_total', 'router_routing_duration_seconds',
        ], array_keys($got));
        self::assertEqualsCanonicalizing([
            self::routed('commandRouter', self::COMMAND, 'error', 1),
            self::routed('commandRouter', self::COMMAND, 'success', 2),
            self::routed('queryRouter', self::QUERY, 'error', 2),
        ], $got['router_messages_routed_total']['points']);
        $labels = static fn (string $metric): array => array_map(static fn (array $p): array => array_keys($p['labels']), $got[$metric]['points']);
        self::assertSame(['s', [['router_name', 'message_type'], ['router_name', 'message_type']]], [$got['router_routing_duration_seconds']['unit'], $labels('router_routing_duration_seconds')]);
        self::assertSame([['labels' => ['operation' => 'writeEvents', 'status' => 'success'], 'value' => 2]], $got[$store . '_operation_total']['points']);
        self::assertSame(['s', [['operation']]], [$got[$store . '_operation_duration_seconds']['unit'], $labels($store . '_operation_duration_seconds')]);
        self::assertSame(['unit' => 'By', 'points' => [['labels' => [], 'value' => 2]]], $got[$store . '_event_size_bytes']);
    }

    // blueprint-test: R3-5.failed-append-is-an-error-span
    #[DataProvider('targets')]
    public function testAnAppendThatFailsItsPreconditionIsAnErrorSpanAndCount(string $target): void
    {
        $store = self::storeOf($target);
        self::assertSame([[[200, null], [409, 'SUBJECT_NOT_PRISTINE']], [false, true], ['error' => 1, 'success' => 1]], self::inApp($target, self::TRACED . <<<'PHP'
        $list = static function (): array {
            $answer = post('/listing/list-company', ['id' => 'd1', 'name' => 'Firma', 'email' => 'firma@example.org']);
            return [$answer['status'], $answer['body']['details']['errorCode'] ?? null];
        };
        $answers = [$list(), $list()];
        $total = [];
        foreach ($measured()[$input . '_operation_total']['points'] as $p) {
            $total[$p['labels']['status']] = $p['value'];
        }
        ksort($total);
        return [$answers, array_column($spans($input . '.writeEvents'), 'error'), $total];
        PHP, $store, 'external-systems'));
    }

    // blueprint-test: R3-6.refused-field-is-a-router-error
    #[DataProvider('targets')]
    public function testARefusedFieldIsAnErrorOfTheRouter(string $target): void
    {
        self::assertSame([400, 'INVALID_INPUT', [true], [self::routed('commandRouter', self::COMMAND, 'error', 1)]], self::inApp($target, self::TRACED . <<<'PHP'
        $answer = post('/listing/list-company', $company('a', 7));
        return [$answer['status'], $answer['body']['error'], array_column($spans('router.route'), 'error'), $measured()['router_messages_routed_total']['points']];
        PHP, example: self::DIRECTORY));
    }

    // blueprint-test: R3-6.not-json-never-reaches-the-router
    #[DataProvider('targets')]
    public function testABodyThatIsNotJsonNeverReachesTheRouter(string $target): void
    {
        self::assertSame([400, 'INVALID_BODY', [['HTTP POST /listing/list-company', true]], []], self::inApp($target, self::TRACED . <<<'PHP'
        $answer = post('/listing/list-company', 'not json');
        return [$answer['status'], $answer['body']['details']['errorCode'], array_map(static fn (array $s): array => [$s['name'], $s['error']], $spans()), $measured()['router_messages_routed_total']['points'] ?? []];
        PHP, example: self::DIRECTORY));
    }

    // blueprint-test: R3-5.no-endpoint-no-telemetry
    #[DataProvider('targets')]
    public function testWithoutAnEndpointNothingIsExported(string $target): void
    {
        $quiet = <<<'PHP'
        use App\Shared\Ops\Telemetry;
        use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
        use OpenTelemetry\API\Trace\NoopTracerProvider;
        boot();
        started();
        // one port for both signals, where an exporter without an endpoint would go
        $collector = @stream_socket_server('tcp://127.0.0.1:4318');
        $status = get('/listing/find-companies')['status'];
        Telemetry::route('queryRouter', 'x', 'c', static fn () => null);
        (new ReflectionMethod(Telemetry::class, 'flush'))->invoke(null);
        $providers = array_map(static fn (string $name): ?string => ($p = (new ReflectionProperty(Telemetry::class, $name))->getValue()) === null ? null : $p::class, ['tracers', 'meters']);
        $called = $collector !== false && @stream_socket_accept($collector, 0) !== false;
        return [$status, $providers === [NoopTracerProvider::class, NoopMeterProvider::class], $called, $collector !== false];
        PHP;
        self::withApp($target, static function (App $app) use ($quiet): void {
            unset($app->env['OTEL_SDK_DISABLED']);
            self::assertSame([200, true, false, true], $app->ask(self::KIT . $quiet));
        }, self::DIRECTORY);
    }

    // blueprint-test: R3-8.minted-ids-are-uuidv7
    #[DataProvider('targets')]
    public function testMintedIdsAreUuidV7AndSortByTime(string $target): void
    {
        $ids = self::inApp($target, self::TRACED . <<<'PHP'
        return array_map(static function (string $slug) use ($company): string {
            usleep(6_000);
            return post('/listing/list-company', $company($slug))['body']['id'];
        }, ['a', 'b']);
        PHP, example: self::DIRECTORY);
        foreach ($ids as $id) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id);
        }
        self::assertLessThan(0, strcmp($ids[0], $ids[1]));
    }

    private static function storeOf(string $target): string
    {
        return $target === App::ESDB ? 'eventsourcingdb' : 'postgresql';
    }

    /** @return array{labels: array<string, string>, value: int} */
    private static function routed(string $router, string $type, string $status, int $value): array
    {
        return ['labels' => ['router_name' => $router, 'message_type' => $type, 'status' => $status], 'value' => $value];
    }
}
