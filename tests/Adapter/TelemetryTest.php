<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use Esdm\Generator\Tests\Extensions\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * The family's telemetry names (blueprint R3-5, R3-6): run inside the generated directory app, its kernel
 * handling the requests against the real stores, with in-memory exporters. Also the query refusal
 * codes and the minted ids of the same requests (R3-7, R3-8).
 * The live run needs `ESDM_TEST_TELEMETRY_APP` (the built app's directory) and the store URLs.
 */
final class TelemetryTest extends TestCase
{
    private const UUID_V7 = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /** Catches a controller that refuses a parsed body before the router, or a query outside it. */
    public function testEveryCommandAndQueryIsRoutedAndOnlyABodyThatIsNoJsonIsRefusedBefore(): void
    {
        foreach (['pg', 'esdb'] as $target) {
            $controller = Fixtures::files('directory', $target)['src/Listing/Api/ListingController.php'];
            $route = (int) strpos($controller, "Telemetry::route(Telemetry::COMMAND_ROUTER, 'directory.company.list-company'");
            self::assertGreaterThan(0, $route, $target);
            self::assertGreaterThan($route, (int) strpos($controller, 'Payload::check($data, $types)'), $target . ': the field check runs inside the route');
            self::assertLessThan($route, (int) strpos($controller, "Errors::invalidInput('list-company');"), $target . ': a body that is no JSON never reaches the router');
            self::assertStringContainsString("Telemetry::route(\\App\\Shared\\Ops\\Telemetry::QUERY_ROUTER, 'directory.listing.find-companies'", $controller, $target);
        }
    }

    public function testSpanAndMetricNamesARefused400InsideTheRouterQueryCodesAndUuidV7Ids(): void
    {
        $app = getenv('ESDM_TEST_TELEMETRY_APP');
        $store = getenv('ESDM_TEST_TELEMETRY_STORE');
        if (!is_string($app) || !is_file($app . '/src/Listing/Api/ListingController.php') || !in_array($store, ['postgresql', 'eventsourcingdb'], true)) {
            self::markTestSkipped('needs ESDM_TEST_TELEMETRY_APP (the built directory app) and ESDM_TEST_TELEMETRY_STORE');
        }
        $driver = (string) tempnam(sys_get_temp_dir(), 'telemetry');
        file_put_contents($driver, (string) file_get_contents(__DIR__ . '/telemetry-driver.php'));
        $out = [];
        exec(sprintf('cd %s && php bin/console app:boot >/dev/null 2>&1; php %s 2>&1', escapeshellarg($app), escapeshellarg($driver)), $out, $code);
        unlink($driver);
        $result = json_decode((string) end($out), true);
        self::assertIsArray($result, implode("\n", $out));

        [$first, $second] = $result['ids'];
        self::assertMatchesRegularExpression(self::UUID_V7, (string) $first);
        self::assertMatchesRegularExpression(self::UUID_V7, (string) $second);
        self::assertLessThan(0, strcmp((string) $first, (string) $second), 'a later minted id sorts later');
        self::assertSame([
            'badField' => ['status' => 400, 'error' => 'INVALID_INPUT', 'errorCode' => 'INVALID_INPUT', 'parameter' => null],
            'notJson' => ['status' => 400, 'error' => 'INVALID_INPUT', 'errorCode' => 'INVALID_BODY', 'parameter' => null],
            'badParameter' => ['status' => 400, 'error' => 'INVALID_INPUT', 'errorCode' => 'INVALID_PARAMETER', 'parameter' => 'page'],
            'unknownParameter' => ['status' => 400, 'error' => 'INVALID_INPUT', 'errorCode' => 'UNKNOWN_PARAMETER', 'parameter' => 'district'],
        ], $result['answers']);

        $storeSpan = $store . '.writeEvents';
        $names = ['HTTP GET /listing/find-companies', 'HTTP POST /listing/list-company', 'router.route', $storeSpan];
        sort($names);
        self::assertSame($names, $result['spanNames'], 'no other span');
        $sorted = static function (array $attributes): array {
            ksort($attributes);

            return $attributes;
        };
        $server = static fn (int $status): array => ['kind' => 'server', 'error' => $status >= 400, 'attributes' => $sorted(['http.method' => 'POST', 'url.path' => '/listing/list-company', 'http.status_code' => $status, 'correlation_id' => 'string', 'http.target' => 'http://localhost/listing/list-company'])];
        self::assertSame([$server(200), $server(200), $server(400), $server(400)], $result['server']);
        $routed = static fn (string $router, string $type, bool $error): array => ['kind' => 'internal', 'error' => $error, 'attributes' => $sorted([
            'messaging.system' => 'nimbusRouter', 'messaging.router_name' => $router, 'messaging.operation' => 'route', 'messaging.destination' => $type, 'correlation_id' => 'string',
        ])];
        $command = 'directory.company.list-company';
        $query = 'directory.listing.find-companies';
        // the body that is not JSON never reaches the router; every other refusal is a failed route
        self::assertSame([
            $routed('commandRouter', $command, false),
            $routed('commandRouter', $command, false),
            $routed('commandRouter', $command, true),
            $routed('queryRouter', $query, true),
            $routed('queryRouter', $query, true),
        ], $result['routed']);
        $write = ['kind' => 'client', 'error' => false, 'attributes' => $sorted(['db.system' => $store, 'db.operation' => 'writeEvents'])];
        self::assertSame([$write, $write], $result['store']);

        self::assertSame([
            ['name' => $store . '_event_size_bytes', 'unit' => 'By', 'points' => [['labels' => [], 'value' => 'n']]],
            ['name' => $store . '_operation_duration_seconds', 'unit' => 's', 'points' => [['labels' => ['operation' => 'writeEvents'], 'value' => 'n']]],
            ['name' => $store . '_operation_total', 'unit' => '', 'points' => [['labels' => ['operation' => 'writeEvents', 'status' => 'success'], 'value' => 2]]],
            ['name' => 'router_messages_routed_total', 'unit' => '', 'points' => [
                ['labels' => ['message_type' => $command, 'router_name' => 'commandRouter', 'status' => 'error'], 'value' => 1],
                ['labels' => ['message_type' => $command, 'router_name' => 'commandRouter', 'status' => 'success'], 'value' => 2],
                ['labels' => ['message_type' => $query, 'router_name' => 'queryRouter', 'status' => 'error'], 'value' => 2],
            ]],
            ['name' => 'router_routing_duration_seconds', 'unit' => 's', 'points' => [
                ['labels' => ['message_type' => $command, 'router_name' => 'commandRouter'], 'value' => 'n'],
                ['labels' => ['message_type' => $query, 'router_name' => 'queryRouter'], 'value' => 'n'],
            ]],
        ], $result['metrics']);
    }
}
