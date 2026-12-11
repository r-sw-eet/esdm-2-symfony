<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Generator;

use Esdm\Generator\Tests\Live\App;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** What the generator writes and says: the compose file, modules.json, its command line, and the same bytes every time. */
final class GeneratorOutputTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const EXAMPLES = ['directory', 'external-systems', 'library', 'orders', 'search', 'todo', 'trials', 'users'];
    private const NAMES = [App::POSTGRES => 'symfony-patchlevel-postgres', App::ESDB => 'symfony-eventsourcingdb'];

    /** @var list<string> */
    private array $folders = [];

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function targets(): array
    {
        return array_combine(App::TARGETS, array_map(static fn (string $target): array => [$target], App::TARGETS));
    }

    // blueprint-test: R7-12.app-starts-after-healthy-stores
    #[DataProvider('targets')]
    public function testApiAndWorkerStartAfterHealthyStores(string $target): void
    {
        $services = self::compose($target)['services'];
        $stores = self::storesOf($services);
        self::assertCount(2, $stores);
        foreach ($stores as $store) {
            self::assertGreaterThan(1, count($services[$store]['healthcheck']['test']), $store);
            foreach (['api', 'worker'] as $role) {
                self::assertSame(['condition' => 'service_healthy'], $services[$role]['depends_on'][$store], $role);
            }
        }
    }

    // blueprint-test: R7-12.store-data-is-on-named-volumes
    #[DataProvider('targets')]
    public function testTheDataOfEveryStoreIsOnANamedVolume(string $target): void
    {
        $compose = self::compose($target);
        $data = ['eventstore' => $target === App::ESDB ? '/var/lib/esdb' : '/var/lib/postgresql/data', 'readstore' => '/data/db'];
        self::assertEqualsCanonicalizing(array_keys($data), self::storesOf($compose['services']));
        foreach ($data as $store => $path) {
            $mounts = array_values(array_filter($compose['services'][$store]['volumes'], static fn (string $v): bool => preg_match('#^[\w-]+:' . $path . '$#D', $v) === 1));
            self::assertCount(1, $mounts, $store);
            self::assertArrayHasKey(strstr($mounts[0], ':', true), $compose['volumes'], $store);
        }
        if ($target === App::ESDB) {
            $command = $compose['services']['eventstore']['command'];
            self::assertContains('--data-directory=/var/lib/esdb', $command);
            self::assertStringNotContainsString('temporary', implode(' ', $command));
        }
    }

    // blueprint-test: R7-12.postgresql-is-healthy-on-tcp
    public function testTheHealthcheckOfPostgresAsksOverTcp(): void
    {
        self::assertMatchesRegularExpression('/pg_isready\b.*-h 127\.0\.0\.1\b/', implode(' ', self::compose(App::POSTGRES)['services']['eventstore']['healthcheck']['test']));
    }

    // blueprint-test: R6-5.modules-json-names-versions
    #[DataProvider('targets')]
    public function testModulesJsonNamesTheVersionsOfTheGeneratorAndTheBlueprint(string $target): void
    {
        $package = self::json((string) file_get_contents(self::ROOT . '/composer.json'));
        $catalog = self::json((string) file_get_contents(self::ROOT . '/../esdm-extensions/blueprint/tests.json'));
        $modules = self::json(App::files('todo', $target)['modules.json']);
        self::assertSame([$package['version'], $catalog['blueprint']], [$modules['generatorVersion'], $modules['blueprint']]);
        $line = static fn (string $version): string => preg_match('/^(\d+\.\d+)\.\d+$/D', $version, $m) === 1 ? $m[1] : $version;
        self::assertMatchesRegularExpression('/^\d+\.\d+$/D', $line($modules['generatorVersion']));
        self::assertSame($line($modules['blueprint']), $line($modules['generatorVersion']));
    }

    // blueprint-test: P1001-5.modules-json-passes-the-check
    #[DataProvider('targets')]
    public function testModulesJsonOfEveryExamplePassesTheCheckOfTheModuleMap(string $target): void
    {
        foreach (self::EXAMPLES as $example) {
            $app = App::write(App::files($example, $target), $target);
            $this->folders[] = $app->dir;
            exec('rm -rf ' . escapeshellarg($app->dir . '/vendor'));
            exec('python3 ' . escapeshellarg(self::ROOT . '/../esdm-extensions/conformance/modules.py') . ' check ' . escapeshellarg($app->dir) . ' --mode enforce 2>&1', $said, $code);
            self::assertSame(0, $code, $example . ': ' . implode("\n", $said));
        }
    }

    // blueprint-test: P1001-5.generation-is-deterministic
    #[DataProvider('targets')]
    public function testTwoRunsWriteTheSameBytes(string $target): void
    {
        foreach (self::EXAMPLES as $example) {
            [$a, $b] = [$this->written($example, $target), $this->written($example, $target)];
            self::assertNotSame([], preg_grep('#/modules\.json$#D', array_keys($a)), $example);
            self::assertSame(array_keys($a), array_keys($b), $example);
            self::assertSame([], array_keys(array_diff_assoc($a, $b)), $example);
        }
    }

    // blueprint-test: R7-13.targets-json-has-three-keys
    public function testTargetsJsonListsEveryTargetWithNameDescriptionAndSlug(): void
    {
        [$code, $said] = self::main('targets', '--json');
        self::assertSame(0, $code, $said);
        $targets = self::json($said);
        self::assertCount(count(App::TARGETS), $targets);
        foreach ($targets as $target) {
            self::assertEqualsCanonicalizing(['description', 'name', 'slug'], array_keys($target));
            self::assertSame($target, array_filter($target, static fn (mixed $v): bool => is_string($v) && $v !== ''));
            [$code, $said] = self::main('generate', self::example('todo'), '--out', $this->folder(), '--target', $target['name'], '--skip-lint');
            self::assertSame(0, $code, $said);
        }
    }

    // blueprint-test: R7-19.slug-names-the-store
    public function testEverySlugNamesTheGeneratorAndItsStoreAndIsWhereTheTargetWrites(): void
    {
        [$code, $said] = self::main('targets', '--json');
        self::assertSame(0, $code, $said);
        $slugs = array_column(self::json($said), 'slug');
        self::assertCount(count(App::TARGETS), array_unique($slugs));
        foreach ($slugs as $slug) {
            $out = $this->folder();
            [$code, $said] = self::main('generate', self::example('todo'), '--out', $out, '--target', $slug, '--skip-lint');
            self::assertSame(0, $code, $said);
            self::assertSame([$slug], array_values(array_diff(scandir($out) ?: [], ['.', '..'])));
            $store = self::json((string) file_get_contents("$out/$slug/modules.json"))['eventStore'];
            self::assertSame('symfony-' . ['eventsourcingdb' => 'esdb', 'postgresql' => 'postgres'][$store], $slug);
        }
    }

    // blueprint-test: R7-1.unknown-lifecycle-is-refused
    public function testALifecycleNobodyKnowsIsRefusedAndNothingIsWritten(): void
    {
        [$code, $said, $written] = $this->refused(static function (string $text): string {
            $documents = explode("\n---\n", $text);
            foreach ($documents as &$document) {
                if (preg_match('/^kind: command$/m', $document) === 1 && preg_match('/^name: add-task$/m', $document) === 1) {
                    $document = str_contains($document, 'esdm-extensions.io/lifecycle:')
                        ? (string) preg_replace('/(esdm-extensions\.io\/lifecycle:) \w+/', '$1 explode', $document)
                        : $document . "\nmetadata:\n  annotations:\n    esdm-extensions.io/lifecycle: explode";
                }
            }

            return implode("\n---\n", $documents);
        }, '--skip-lint');
        self::assertSame([1, []], [$code, $written], $said);
        self::assertStringContainsString('explode', $said);
        self::assertMatchesRegularExpression('/add-task|todo\.esdm\.yaml/', $said);
    }

    // blueprint-test: R9-14.every-finding-is-printed
    public function testEveryFindingIsPrintedAndNothingIsWritten(): void
    {
        $model = 'model/courses.esdm.yaml';
        $dir = App::exampleDir('courses', [
            ['file' => $model, 'from' => 'readModel: notices', 'to' => 'readModel: notes'],
            ['file' => $model, 'from' => 'rule: seats >= 1', 'to' => 'rule: places >= 1'],
            ['file' => $model, 'from' => 'rule: price > 0', 'to' => 'rule: price'],
            ['file' => 'model/course.statemachine.yaml', 'from' => 'minimum-changed, ', 'to' => ''],
        ]);
        $out = $this->folder();
        [$code, $said] = self::main('generate', $dir, '--out', $out, '--target', 'symfony-postgres', '--skip-lint');
        App::remove($dir);
        preg_match_all('/^\s*((?:error|warning) (?:core|\d{4} [EW]\d+)): /m', $said, $found);
        $heads = $found[1];
        sort($heads);
        self::assertSame([1, ['error 0002 E2', 'error 0002 E4', 'error core', 'warning 0001 W1'], []], [$code, $heads, glob($out . '/*')], $said);
    }

    // blueprint-test: R10-19.files-of-the-last-generation-go
    #[DataProvider('targets')]
    public function testAFileThatIsNoLongerGeneratedIsRemovedAndEveryOtherOneStays(string $target): void
    {
        $base = $this->folder();
        $written = static function (array $edits) use ($base, $target): array {
            $dir = App::exampleDir('courses', $edits);
            [$code, $said] = self::main('generate', $dir, '--out', $base . '/app', '--target', $target === App::ESDB ? 'symfony-eventsourcingdb' : 'symfony-postgres', '--skip-lint');
            App::remove($dir);
            self::assertSame(0, $code, $said);
            [$list] = glob($base . '/app/*/.generated-files');

            return [dirname($list), file($list, FILE_IGNORE_NEW_LINES)];
        };
        [$app, $first] = $written([]);
        $gone = array_values(array_filter($first, static fn (string $path): bool => str_contains($path, 'BillAndTell')));
        self::assertNotSame([], $gone);
        file_put_contents($base . '/app/keep', 'mine');
        file_put_contents($app . '/src/Mine.php', "<?php\n");
        file_put_contents($app . '/.generated-files', "../keep\n", FILE_APPEND);
        $text = (string) file_get_contents(dirname(__DIR__) . '/family/examples/courses/model/courses.esdm.yaml');
        preg_match('/^apiVersion: \S+\nkind: policy\n.*?^---\n/ms', $text, $policy);
        [, $second] = $written([['file' => 'model/courses.esdm.yaml', 'from' => $policy[0], 'to' => '']]);
        self::assertSame([[], true, true], [array_values(array_filter($gone, static fn (string $path): bool => file_exists($app . '/' . $path))), is_file($base . '/app/keep'), is_file($app . '/src/Mine.php')]);
        self::assertSame(array_values(array_diff($first, $gone)), $second);
        $there = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $there[] = substr($file->getPathname(), strlen($app) + 1);
        }
        self::assertEqualsCanonicalizing([...$second, '.generated-files', 'src/Mine.php'], $there);
    }

    // blueprint-test: S3-generator.external-lint-refusal-writes-nothing
    public function testAModelTheExternalLintRefusesWritesNothing(): void
    {
        [$code, $said, $written] = $this->refused(static fn (string $text): string => str_replace('kind: bounded-context', 'kind: bounded-contexts', $text));
        self::assertSame([1, []], [$code, $written], $said);
        self::assertStringContainsString('value must be one of', $said);
        self::assertStringContainsString('todo.esdm.yaml', $said);
    }

    /** @return array<string, mixed> */
    private static function compose(string $target): array
    {
        return Yaml::parse(App::files('library', $target)['compose.yaml']);
    }

    /** @param array<string, array<string, mixed>> $services @return list<string> */
    private static function storesOf(array $services): array
    {
        return array_keys(array_filter($services, static fn (array $s): bool => !isset($s['build'])));
    }

    /** @return array<string, string> by path */
    private function written(string $example, string $target): array
    {
        $out = $this->folder();
        [$code, $said] = self::main('generate', self::example($example), '--out', $out, '--target', self::NAMES[$target], '--skip-lint');
        self::assertSame(0, $code, $said);
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($out, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[substr((string) $file, strlen($out))] = (string) file_get_contents((string) $file);
        }
        ksort($files);

        return $files;
    }

    /** @param \Closure(string): string $edit of the `todo` model @return array{0: int, 1: string, 2: list<string>} */
    private function refused(\Closure $edit, string ...$flags): array
    {
        $model = $this->folder();
        $out = $this->folder();
        $text = (string) file_get_contents(self::example('todo') . '/model/todo.esdm.yaml');
        self::assertNotSame($text, $edit($text));
        mkdir($model . '/model');
        file_put_contents($model . '/model/todo.esdm.yaml', $edit($text));
        [$code, $said] = self::main('generate', $model, '--out', $out, '--target', self::NAMES[App::ESDB], ...$flags);

        return [$code, $said, array_values(array_diff((array) scandir($out), ['.', '..']))];
    }

    private static function example(string $name): string
    {
        return self::ROOT . '/examples/' . $name;
    }

    private function folder(): string
    {
        $folder = sys_get_temp_dir() . '/esdm-out-' . bin2hex(random_bytes(6));
        mkdir($folder);

        return $this->folders[] = $folder;
    }

    /** @return array{0: int, 1: string} */
    private static function main(string ...$arguments): array
    {
        exec('cd ' . escapeshellarg(self::ROOT) . ' && COLUMNS=400 ESDM_BIN=tools/esdm php bin/esdmgen ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $said, $code);

        return [$code, implode("\n", $said)];
    }

    /** @return array<array-key, mixed> */
    private static function json(string $text): array
    {
        return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
    }
}
