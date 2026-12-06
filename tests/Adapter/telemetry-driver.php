<?php

declare(strict_types=1);

// Runs in the built directory app (cwd): its kernel handles the requests, in-memory exporters take the telemetry.

use App\Kernel;
use App\Shared\Ops\Telemetry;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as MetricMemory;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;

require getcwd() . '/vendor/autoload.php';

$spans = new InMemoryExporter();
$metrics = new MetricMemory();
$reader = new ExportingReader($metrics);
Telemetry::use(
    TracerProvider::builder()->addSpanProcessor(new SimpleSpanProcessor($spans))->build(),
    MeterProvider::builder()->addReader($reader)->build(),
);
(new Dotenv())->bootEnv(getcwd() . '/.env');
$kernel = new Kernel('prod', false);

$tag = substr(bin2hex(random_bytes(4)), 0, 8);
$company = static fn (string $slug, mixed $name = 'Firma'): string => (string) json_encode(['slug' => $slug, 'name' => $name, 'district' => 'ML', 'branchCodes' => [], 'listedOn' => '2026-01-01']);
$call = static function (string $method, string $path, ?string $body = null) use ($kernel): array {
    $request = Request::create($path, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $json = json_decode((string) $response->getContent(), true);

    return ['status' => $response->getStatusCode(), 'id' => $json['id'] ?? null, 'error' => $json['error'] ?? null, 'errorCode' => $json['details']['errorCode'] ?? null, 'parameter' => $json['details']['parameter'] ?? null];
};

$first = $call('POST', '/listing/list-company', $company('a-' . $tag));
usleep(5_000);
$second = $call('POST', '/listing/list-company', $company('b-' . $tag));
$strip = static fn (array $a): array => array_diff_key($a, ['id' => true]);
$answers = [
    'badField' => $strip($call('POST', '/listing/list-company', $company('c-' . $tag, 7))),
    'notJson' => $strip($call('POST', '/listing/list-company', 'not json')),
    'badParameter' => $strip($call('GET', '/listing/find-companies?page=two')),
    'unknownParameter' => $strip($call('GET', '/listing/find-companies?district=ML')),
];
$reader->collect();

$kinds = [SpanKind::KIND_INTERNAL => 'internal', SpanKind::KIND_SERVER => 'server', SpanKind::KIND_CLIENT => 'client'];
$finished = $spans->getSpans();
$named = static function (string $name) use ($finished, $kinds): array {
    $out = [];
    foreach ($finished as $span) {
        if ($span->getName() === $name) {
            $attributes = $span->getAttributes()->toArray();
            if (isset($attributes['correlation_id'])) {
                $attributes['correlation_id'] = gettype($attributes['correlation_id']);
            }
            ksort($attributes);
            $out[] = ['kind' => $kinds[$span->getKind()] ?? (string) $span->getKind(), 'error' => $span->getStatus()->getCode() === StatusCode::STATUS_ERROR, 'attributes' => $attributes];
        }
    }

    return $out;
};
$names = array_values(array_unique(array_map(static fn ($s): string => $s->getName(), $finished)));
sort($names);
$shown = [];
foreach ($metrics->collect() as $metric) {
    $points = [];
    foreach ($metric->data->dataPoints as $point) {
        $labels = $point->attributes->toArray();
        ksort($labels);
        $points[] = ['labels' => $labels, 'value' => $metric->data instanceof Histogram ? 'n' : $point->value];
    }
    usort($points, static fn (array $a, array $b): int => strcmp((string) json_encode($a['labels']), (string) json_encode($b['labels'])));
    $shown[] = ['name' => $metric->name, 'unit' => $metric->unit, 'points' => $points];
}
usort($shown, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
$store = getenv('ESDM_TEST_TELEMETRY_STORE') . '.writeEvents';
$server = $named('HTTP POST /listing/list-company');
$routed = $named('router.route');
echo json_encode(['ids' => [$first['id'], $second['id']], 'answers' => $answers, 'spanNames' => $names, 'server' => $server, 'routed' => $routed, 'store' => $named($store), 'metrics' => $shown]) . "\n";
