<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Generator;

use Esdm\Generator\Conformance\ConformanceParts;
use Esdm\Generator\Conformance\ConformanceRules;
use Esdm\Generator\Tests\Live\App;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/../../scripts/ConformanceRules.php';
require_once __DIR__ . '/../../scripts/ConformanceParts.php';

/** The conformance runner itself; its pure steps are in the vectors `runner-*`. */
final class ConformanceRunnerTest extends TestCase
{
    private const WIRING = __DIR__ . '/../family/examples/0010-external-systems/external-systems';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/esdm-c4-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array<string, array{0: string}> */
    public static function targets(): array
    {
        return array_combine(App::TARGETS, array_map(static fn (string $target): array => [$target], App::TARGETS));
    }

    // blueprint-test: C4-3.override-publishes-only-the-api
    #[DataProvider('targets')]
    public function testOfTheAppOnlyTheApiHasAPortAndBothRolesCallTheMock(string $target): void
    {
        foreach (['compose.yaml', 'compose.override.yaml'] as $file) {
            file_put_contents($this->dir . '/' . $file, App::files('0010-external-systems', $target)[$file]);
        }
        $emitted = ConformanceParts::merged($this->dir, 'esdm-c4');
        $services = ConformanceParts::runCompose($emitted, ['api' => 18120, 'mock' => 18124], ConformanceParts::wiring(self::WIRING), '/c4mock.php')['services'];
        self::assertSame(['127.0.0.1:18124:9000'], $services['mock']['ports']);
        unset($services['mock']);
        self::assertSame(['api' => ['127.0.0.1:18120:8000']], array_filter(array_map(static fn (array $s): ?array => $s['ports'] ?? null, $services)));
        foreach (['api', 'worker'] as $role) {
            $env = $services[$role]['environment'];
            self::assertSame(
                ['http://mock:9000/postbox', 'http://mock:9000/psp', ConformanceParts::WEBHOOK_SECRET, $role],
                [$env['POSTBOX_BASE_URL'], $env['PSP_BASE_URL'], $env['PSP_WEBHOOK_SECRET'], $env['APP_ROLE']],
            );
            self::assertNotContains('', [$env['POSTBOX_API_KEY'], $env['PSP_API_KEY'], $env['ESDB_API_TOKEN'] ?? $env['DATABASE_URL']]);
            self::assertSame($role === 'api' ? 'true' : null, $env['DEV_CONSOLE'] ?? null);
        }
    }

    public function testAnEmptyMapOfABodyStaysAnObject(): void
    {
        $body = ConformanceParts::mapsKept(Yaml::parse('{ a: {}, b: [], c: { d: [{}] } }', Yaml::PARSE_OBJECT_FOR_MAP));
        self::assertSame('{"a":{},"b":[],"c":{"d":[{}]}}', json_encode($body));
    }

    public function testAPolledStepWaitsForTheRowItNames(): void
    {
        $step = ['min_rows' => 1, 'row_has' => ['minimum' => 2]];
        $has = static fn (string $answer, array $of): bool => ConformanceRules::hasRows($of, json_decode($answer));
        self::assertFalse($has('{"items":[],"total":0}', $step));
        self::assertFalse($has('{"items":[{"id":"a","minimum":1},{"id":"b"}],"total":2}', $step));
        self::assertTrue($has('{"items":[{"id":"a","minimum":1},{"id":"b","minimum":2}],"total":2}', $step));
        self::assertTrue($has('[{"id":"a"}]', []));
        self::assertFalse($has('[{"id":"a"}]', ['min_rows' => 2]));
    }

    // blueprint-test: C4-5.checkpoint-waits-until-it-settles
    public function testACheckpointWaitsForTheRowOfTheStepBeforeIt(): void
    {
        file_put_contents($this->dir . '/app.php', '<?php header("Content-Type: application/json"); echo microtime(true) - ' . sprintf('%.6F', microtime(true)) . ' < 2 ? \'{"items":[],"total":0}\' : \'{"items":[{"id":"a"}],"total":1}\';');
        $url = $this->serve($this->dir . '/app.php');
        $got = ConformanceParts::converge(static fn (): array => [['status' => 200, 'body' => json_decode((string) file_get_contents($url . '/tasks/list-tasks'))]]);
        self::assertTrue($got['settled']);
        self::assertSame('{"items":[{"id":"a"}],"total":1}', json_encode($got['records'][0]['body']));
    }

    // blueprint-test: C4.mock-fails-the-first-call
    public function testTheMockFailsTheFirstCallOfACapabilityAndKnowsItsRoutes(): void
    {
        file_put_contents($this->dir . '/mock.php', ConformanceParts::MOCK_SOURCE);
        $wiring = ConformanceParts::wiring(self::WIRING);
        $wiring['outbound'] = array_values(array_filter($wiring['outbound'], static fn (array $doc): bool => $doc['system'] === 'postbox'));
        $url = $this->serve($this->dir . '/mock.php', ['MOCK_ROUTES' => json_encode(ConformanceParts::outboundRoutes($wiring)), 'MOCK_STATE' => $this->dir . '/calls.json']);
        $ask = static function (string $method, string $path) use ($url): array {
            $body = file_get_contents($url . $path, false, stream_context_create(['http' => ['method' => $method, 'header' => 'Content-Type: application/json', 'content' => $method === 'POST' ? '{}' : '', 'ignore_errors' => true]]));
            preg_match('/ (\d+)/', $http_response_header[0], $status);

            return [(int) $status[1], json_decode((string) $body, true)];
        };
        $statuses = array_map(static fn (string $path): int => $ask('POST', $path)[0], ['/postbox/smtp/email', '/postbox/smtp/email', '/postbox/unknown']);
        self::assertSame([500, 200, 404], $statuses);
        self::assertSame([200, ['capability' => 'send-transactional-template', 'attempts' => 2]], $ask('GET', '/mock/postbox/calls'));
    }

    // blueprint-test: C4-7.missing-golden-file-fails
    public function testAScenarioWithoutAGoldenFileFailsTheRun(): void
    {
        mkdir($this->dir . '/scenarios');
        file_put_contents($this->dir . '/registry.yaml', "divergences: []\n");
        // no target of its own: nothing is booted, so only the golden file decides
        file_put_contents($this->dir . '/scenarios/none.yaml', "app: none\nmodel: esdm-2-symfony/examples/todo/model\ntargets: []\nsteps: []\ncheckpoints: []\n");
        $run = function (): array {
            exec('C4_DIR=' . escapeshellarg($this->dir) . ' php ' . escapeshellarg(__DIR__ . '/../../scripts/conformance.php') . ' none 2>&1', $said, $code);

            return [$code, implode("\n", $said)];
        };
        [$code, $said] = $run();
        self::assertSame(1, $code, $said);
        self::assertStringContainsString('no golden file', $said);
        mkdir($this->dir . '/golden');
        file_put_contents($this->dir . '/golden/none.observations.json', '{"steps":[],"checkpoints":[]}');
        self::assertSame(0, $run()[0]);
    }

    /** @var list<resource> */
    private array $servers = [];

    /** @param array<string, string> $env */
    private function serve(string $router, array $env = []): string
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $at = (string) stream_socket_get_name($free, false);
        fclose($free);
        $server = proc_open(['php', '-S', $at, $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
        self::assertIsResource($server);
        $this->servers[] = $server;
        for ($n = 0; $n < 200 && @fsockopen('tcp://' . $at) === false; $n++) {
            usleep(25_000);
        }

        return 'http://' . $at;
    }

    protected function assertPostConditions(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
        }
    }
}
