<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use Esdm\Generator\Adapter\SymfonyEventSourcingDb\SymfonyEventSourcingDbAdapter;
use Esdm\Generator\Adapter\SymfonyPostgres\SymfonyPostgresAdapter;
use Esdm\Generator\Model\DocumentLoader;
use Esdm\Generator\Model\ModelFactory;
use Esdm\Generator\Rules\Gates;
use Esdm\Generator\Rules\WiringFiles;

/**
 * A generated app in a directory of its own, with the real packages of the test image. A test runs PHP inside it, in a
 * process of its own: the body sees `$input` and gives its answer with `return`; `use` lines stand at its top.
 */
final class App
{
    public const POSTGRES = 'symfony-postgres';
    public const ESDB = 'symfony-esdb';
    public const TARGETS = [self::POSTGRES, self::ESDB];

    private const FAMILY = __DIR__ . '/../family/examples/';
    private const OWN = __DIR__ . '/../../examples/';
    private const PACKAGES = '/opt/app/vendor';

    /** A body that hangs ends its test instead of the whole run. */
    private const ASK_SECONDS = 300;

    /** @var array<string, array<string, string>> */
    private static array $generated = [];

    private static int $asked = 0;

    /** @param array<string, string> $env */
    private function __construct(public readonly string $target, public readonly string $dir, public array $env)
    {
    }

    /**
     * The files of the app of a shared example, or of one of this repository, with text edits in its model.
     *
     * @param list<array{file: string, from?: ?string, to?: string, drop?: bool}> $edits
     * @return array<string, string>
     */
    public static function files(string $example, string $target, array $edits = [], string $folder = 'model'): array
    {
        return self::$generated[serialize(func_get_args())] ??= (static function () use ($example, $target, $edits, $folder): array {
            $dir = self::exampleDir($example, $edits);
            try {
                return self::generate($dir . '/' . $folder, $dir . '/external-systems', $target, (string) preg_replace('/^\d+-/', '', $example));
            } finally {
                self::remove($dir);
            }
        })();
    }

    /** @return array<string, string> the files of the app of a model a test writes itself */
    public static function ofModel(string $yaml, string $target): array
    {
        $dir = self::temporary('model');
        try {
            file_put_contents($dir . '/model.esdm.yaml', $yaml);

            return self::generate($dir, $dir . '/external-systems', $target, 'own-model');
        } finally {
            self::remove($dir);
        }
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $env
     */
    public static function write(array $files, string $target, array $env = []): self
    {
        $dir = self::temporary('app');
        $files['vendor/autoload.php'] = <<<'PHP_WRAP'
        <?php
        $loader = require '/opt/app/vendor/autoload.php';
        $loader->addPsr4('App\\', dirname(__DIR__) . '/src/');
        return $loader;
        PHP_WRAP;
        $files['vendor/autoload_runtime.php'] = (string) file_get_contents(self::PACKAGES . '/autoload_runtime.php');
        foreach ($files as $path => $text) {
            @mkdir(dirname($dir . '/' . $path), 0777, true);
            file_put_contents($dir . '/' . $path, $text);
        }
        foreach (['bin/console', 'bin/role', 'bin/ops'] as $script) {
            @chmod($dir . '/' . $script, 0755);
        }

        return new self($target, $dir, $env + self::closedProviders($files) + [
            'APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'OTEL_SDK_DISABLED' => 'true',
            'DATABASE_URL' => 'postgresql://app:app@127.0.0.1:1/app', 'ESDB_URL' => 'http://127.0.0.1:1', 'ESDB_API_TOKEN' => 'none',
            'MONGO_URL' => 'mongodb://127.0.0.1:1', 'MONGO_DB' => 'app', 'OPS_HEARTBEAT' => $dir . '/worker.alive',
        ]);
    }

    /**
     * No test reaches a real provider: every external system is at a closed port until a test sets its own receiver.
     *
     * @param array<string, string> $files
     * @return array<string, string>
     */
    private static function closedProviders(array $files): array
    {
        $systems = isset($files['modules.json']) ? json_decode($files['modules.json'], true, 512, JSON_THROW_ON_ERROR)['model']['externalSystems'] : [];
        preg_match_all("/'base' => '.*',\n\s*'env' => '([A-Z0-9_]+)'/", implode("\n", array_filter($files, static fn (string $path): bool => str_contains($path, '/External/'), ARRAY_FILTER_USE_KEY)), $declared);
        $names = array_map(static fn (string $system): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '_', $system)) . '_BASE_URL', $systems);

        return array_fill_keys([...$names, ...$declared[1]], 'http://127.0.0.1:1');
    }

    /** Runs a body in the app and removes the app. @param array<string, string> $files @param array<string, string> $env */
    public static function once(array $files, string $target, string $body, mixed $input = null, array $env = []): mixed
    {
        $app = self::write($files, $target, $env);
        try {
            return $app->ask($body, $input);
        } finally {
            $app->delete();
        }
    }

    /** @param array<string, string> $env */
    public function ask(string $body, mixed $input = null, array $env = []): mixed
    {
        $name = $this->dir . '/ask' . ++self::$asked;
        preg_match_all('/^use [^;(]+;\n/m', $body, $uses);
        $rest = (string) preg_replace('/^use [^;(]+;\n/m', '', $body);
        file_put_contents($name . '.input', json_encode($input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        file_put_contents($name . '.php', "<?php\n" . implode('', $uses[0]) . <<<PHP_WRAP
        require __DIR__ . '/vendor/autoload.php';
        require '{$this->kit()}';
        \$answer = (static function (mixed \$input): mixed {
        {$rest}
        return null;
        })(json_decode(file_get_contents('{$name}.input'), true, 512, JSON_THROW_ON_ERROR));
        file_put_contents('{$name}.answer', json_encode(\$answer, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE));
        PHP_WRAP);
        [$code, $output] = $this->run(['php', $name . '.php'], $env);
        if (!is_file($name . '.answer')) {
            throw new \RuntimeException(sprintf("the app gave no answer (exit %d):\n%s", $code, substr($output, -6000)));
        }

        return json_decode((string) file_get_contents($name . '.answer'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{code: int, answer: mixed} the maintenance command, with the one JSON document it prints */
    public function ops(string ...$arguments): array
    {
        [$code, $output] = $this->run(['php', $this->dir . '/bin/console', 'app:ops', '--no-debug', ...$arguments], [], false);

        return ['code' => $code, 'answer' => trim($output) === '' ? null : json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @return array{0: int, 1: string} the exit code and the output, with that of stderr when `$errors`
     */
    public function run(array $command, array $env = [], bool $errors = true): array
    {
        $log = $this->dir . '/run' . ++self::$asked . '.log';
        $process = proc_open(
            ['timeout', '-k', '2', (string) self::ASK_SECONDS, ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => $errors ? ['redirect', 1] : ['file', $log . '.err', 'w']],
            $pipes,
            $this->dir,
            $env + $this->env + ['PATH' => (string) getenv('PATH'), 'HOME' => '/tmp'],
        );
        if ($process === false) {
            throw new \RuntimeException('cannot start ' . implode(' ', $command));
        }
        $code = proc_close($process);

        return [$code, (string) file_get_contents($log)];
    }

    /** @param list<string> $command @param array<string, string> $env a process that runs beside the test, its output in a file */
    public function start(array $command, array $env = []): Background
    {
        return new Background($command, $this->dir, $env + $this->env + ['PATH' => (string) getenv('PATH'), 'HOME' => '/tmp'], $this->dir . '/run' . ++self::$asked . '.log');
    }

    /** The worker role as the image starts it. */
    public function worker(): Background
    {
        return $this->start(['php', 'bin/console', 'app:worker', '--no-debug']);
    }

    /** The api as the image starts it, or another role of it. @param array<string, string> $env */
    public function api(int $port, array $env = []): Background
    {
        return $this->start(['bin/role'], $env + ['APP_ROLE' => 'api', 'SERVER_NAME' => 'http://:' . $port]);
    }

    public static function freePort(): int
    {
        $free = stream_socket_server('tcp://127.0.0.1:0') ?: throw new \RuntimeException('no port');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);

        return $port;
    }

    public function delete(): void
    {
        self::remove($this->dir);
    }

    private function kit(): string
    {
        return __DIR__ . '/kit.php';
    }

    /** @return array<string, string> */
    private static function generate(string $model, string $wiring, string $target, string $name): array
    {
        $adapter = $target === self::ESDB ? new SymfonyEventSourcingDbAdapter() : new SymfonyPostgresAdapter();

        $read = (new ModelFactory())->create((new DocumentLoader())->loadDirectory($model));
        if (is_dir($wiring)) {
            $read->wiring = WiringFiles::load($model, $wiring);
        }
        $errors = Gates::check($read)->errors;
        if ($errors !== []) {
            throw new \RuntimeException(implode("\n", $errors));
        }

        return $adapter->generate($read, ['namespace' => 'App', 'appName' => $name])->files();
    }

    /** @param list<array{file: string, from?: ?string, to?: ?string, drop?: bool}> $edits without both texts the file is removed */
    public static function exampleDir(string $example, array $edits): string
    {
        $dir = self::temporary('example');
        $from = is_dir(self::FAMILY . $example) ? self::FAMILY . $example : self::OWN . $example;
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f): bool => $f->getFilename() !== 'generated',
        ));
        foreach ($files as $file) {
            $to = $dir . substr($file->getPathname(), strlen($from));
            @mkdir(dirname($to), 0777, true);
            copy($file->getPathname(), $to);
        }
        foreach ($edits as $edit) {
            $path = $dir . '/' . $edit['file'];
            if (($edit['drop'] ?? false) || ($edit['from'] === null && $edit['to'] === null)) {
                unlink($path);
                continue;
            }
            @mkdir(dirname($path), 0777, true);
            $text = $edit['from'] === null ? '' : (string) file_get_contents($path);
            if ($edit['from'] !== null && substr_count($text, $edit['from']) !== 1) {
                throw new \LogicException(sprintf('%s: the edit of %s fits not once', $example, $edit['file']));
            }
            file_put_contents($path, $edit['from'] === null ? $edit['to'] : str_replace($edit['from'], $edit['to'], $text));
        }

        return $dir;
    }

    private static function temporary(string $kind): string
    {
        $dir = sys_get_temp_dir() . '/esdm-' . $kind . '-' . bin2hex(random_bytes(6));
        mkdir($dir);

        return $dir;
    }

    public static function remove(string $dir): void
    {
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
