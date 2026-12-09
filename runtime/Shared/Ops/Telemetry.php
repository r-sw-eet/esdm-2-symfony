<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Ulid;

/**
 * The family's telemetry contract (blueprint R3-5): the HTTP server span, `router.route` per command or
 * query routed, the event store write span, and their metrics. Exported over OTLP/HTTP only when
 * OTEL_EXPORTER_OTLP_ENDPOINT is set; otherwise every call goes to the no-op providers.
 */
final class Telemetry
{
    public const COMMAND_ROUTER = 'commandRouter';
    public const QUERY_ROUTER = 'queryRouter';
    public const EXPORT_INTERVAL_MS = 10_000;
    /** The request attribute that carries the correlation id of an HTTP request. */
    public const CORRELATION = '_correlation_id';

    private const SCOPE = 'esdm2symfony';

    private static ?TracerProviderInterface $tracers = null;
    private static ?MeterProviderInterface $meters = null;
    private static ?string $service = null;
    private static int $pid = 0;
    private static float $exportedAt = 0.0;

    /** @var array<string, CounterInterface|HistogramInterface> instruments of the current meter provider, by name */
    private static array $instruments = [];

    /** Starts the export when an OTLP endpoint is configured; a forked process starts its own. */
    public static function start(string $appName): void
    {
        $endpoint = rtrim((string) getenv('OTEL_EXPORTER_OTLP_ENDPOINT'), '/');
        if ($endpoint === '') {
            return;
        }
        self::$service = (string) (getenv('OTEL_SERVICE_NAME') ?: $appName);
        $resource = ResourceInfo::create(Attributes::create([
            'service.name' => self::$service,
            // every process (and every forked lane) reports its own series
            'service.instance.id' => Uuid::v4()->toRfc4122(),
        ]));
        $transports = new OtlpHttpTransportFactory();
        self::use(
            TracerProvider::builder()->setResource($resource)
                ->addSpanProcessor(BatchSpanProcessor::builder(new SpanExporter($transports->create($endpoint . '/v1/traces', 'application/x-protobuf')))->build())
                ->build(),
            MeterProvider::builder()->setResource($resource)
                ->addReader(new ExportingReader(new MetricExporter($transports->create($endpoint . '/v1/metrics', 'application/x-protobuf'))))
                ->build(),
        );
        self::$pid = getmypid() ?: 0;
        register_shutdown_function(static function (): void {
            if (self::$pid === getmypid()) {
                self::flush();
            }
        });
    }

    /** Hands telemetry to these providers (a test's in-memory ones). */
    public static function use(TracerProviderInterface $tracers, MeterProviderInterface $meters): void
    {
        self::$tracers = $tracers;
        self::$meters = $meters;
        self::$instruments = [];
        self::$exportedAt = microtime(true);
    }

    /** Sends what is due: the metrics every EXPORT_INTERVAL_MS (PHP has no timer thread, so each loop asks). */
    public static function exportIfDue(): void
    {
        if (self::$service !== null && self::$pid !== getmypid()) {
            // a forked lane must not report under its parent's identity
            self::start(self::$service);
        }
        if ((microtime(true) - self::$exportedAt) * 1000 >= self::EXPORT_INTERVAL_MS) {
            self::flush();
        }
    }

    private static function flush(): void
    {
        self::$exportedAt = microtime(true);
        if (self::$tracers instanceof TracerProvider) {
            self::$tracers->forceFlush();
        }
        if (self::$meters instanceof MeterProvider) {
            self::$meters->forceFlush();
        }
    }

    /** The correlation id of a request, which `HttpSpans` has settled. */
    public static function correlationId(Request $request): string
    {
        return (string) ($request->attributes->get(self::CORRELATION) ?? Ulid::generate());
    }

    /**
     * Routes one command or query: the `router.route` span and the router metrics. A throw is a failed route.
     *
     * @template R
     * @param \Closure(): R $route
     * @return R
     */
    public static function route(string $router, string $type, string $correlationId, \Closure $route): mixed
    {
        $span = self::tracer()->spanBuilder('router.route')->setSpanKind(SpanKind::KIND_INTERNAL)->setAttributes([
            'messaging.system' => 'nimbusRouter',
            'messaging.router_name' => $router,
            'messaging.operation' => 'route',
            'messaging.destination' => $type,
            'correlation_id' => $correlationId,
        ])->startSpan();
        $scope = $span->activate();
        $began = hrtime(true);
        $ok = false;
        try {
            $answer = $route();
            $ok = true;

            return $answer;
        } catch (\Throwable $e) {
            $span->recordException($e);

            throw $e;
        } finally {
            $scope->detach();
            self::end($span, $ok);
            $labels = ['router_name' => $router, 'message_type' => $type];
            self::counter('router_messages_routed_total')->add(1, $labels + ['status' => $ok ? 'success' : 'error']);
            self::histogram('router_routing_duration_seconds', 's')->record((hrtime(true) - $began) / 1e9, $labels);
        }
    }

    /**
     * One append call to the event store: the `<store>.writeEvents` span, the operation metrics and the
     * size of every event as the app serializes it.
     *
     * @template T
     * @param 'eventsourcingdb'|'postgresql' $store
     * @param list<string> $events each event as the app serializes it
     * @param \Closure(): T $append
     * @return T
     */
    public static function write(string $store, array $events, \Closure $append): mixed
    {
        $span = self::tracer()->spanBuilder($store . '.writeEvents')->setSpanKind(SpanKind::KIND_CLIENT)->setAttributes([
            'db.system' => $store,
            'db.operation' => 'writeEvents',
        ])->startSpan();
        $began = hrtime(true);
        $ok = false;
        try {
            $done = $append();
            $ok = true;

            return $done;
        } catch (\Throwable $e) {
            $span->recordException($e);

            throw $e;
        } finally {
            self::end($span, $ok);
            self::counter($store . '_operation_total')->add(1, ['operation' => 'writeEvents', 'status' => $ok ? 'success' : 'error']);
            self::histogram($store . '_operation_duration_seconds', 's')->record((hrtime(true) - $began) / 1e9, ['operation' => 'writeEvents']);
            foreach ($events as $event) {
                self::histogram($store . '_event_size_bytes', 'By')->record(strlen($event));
            }
        }
    }

    /** The HTTP server span of a request; the caller ends it with its status through `answered`. */
    public static function request(string $method, string $path, string $correlationId): SpanInterface
    {
        return self::tracer()->spanBuilder('HTTP ' . $method . ' ' . $path)->setSpanKind(SpanKind::KIND_SERVER)->setAttributes([
            'http.method' => $method,
            'url.path' => $path,
            // without the query string, which holds what a person typed
            'http.target' => $path,
            'correlation_id' => $correlationId,
        ])->startSpan();
    }

    public static function answered(SpanInterface $span, int $status): void
    {
        $span->setAttribute('http.status_code', $status);
        self::end($span, $status < 400);
    }

    private static function end(SpanInterface $span, bool $ok): void
    {
        if (!$ok) {
            $span->setStatus(StatusCode::STATUS_ERROR);
        }
        $span->end();
    }

    private static function tracer(): TracerInterface
    {
        return (self::$tracers ??= new NoopTracerProvider())->getTracer(self::SCOPE);
    }

    private static function meter(): MeterInterface
    {
        return (self::$meters ??= new NoopMeterProvider())->getMeter(self::SCOPE);
    }

    private static function counter(string $name): CounterInterface
    {
        $counter = self::$instruments[$name] ??= self::meter()->createCounter($name);
        assert($counter instanceof CounterInterface);

        return $counter;
    }

    private static function histogram(string $name, string $unit): HistogramInterface
    {
        $histogram = self::$instruments[$name] ??= self::meter()->createHistogram($name, $unit);
        assert($histogram instanceof HistogramInterface);

        return $histogram;
    }
}
