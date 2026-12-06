<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A generator run is a pure function of the model: two runs in two processes write the same bytes,
 * modules.json included, whatever order the file system lists a directory in.
 */
final class ByteStableTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function targets(): iterable
    {
        yield 'pg' => ['symfony-postgres'];
        yield 'esdb' => ['symfony-eventsourcingdb'];
    }

    /** Catches output that follows a listing order, a hash seed or the clock instead of the model alone. */
    #[DataProvider('targets')]
    public function testTwoRunsInTwoProcessesWriteTheSameBytes(string $target): void
    {
        $root = dirname(__DIR__, 2);
        $apps = array_values(array_filter(scandir($root . '/examples') ?: [], static fn (string $d): bool => $d[0] !== '.' && is_dir($root . '/examples/' . $d)));
        sort($apps);
        self::assertNotEmpty($apps);
        foreach ($apps as $app) {
            [$first, $second] = [$this->generate($root, $app, $target), $this->generate($root, $app, $target)];
            self::assertNotSame([], preg_grep('#(^|/)modules\.json$#', array_keys($first)), $app . ': modules.json is written');
            self::assertSame(array_keys($first), array_keys($second), $app . ': the same files');
            foreach ($first as $path => $hash) {
                self::assertSame($hash, $second[$path], $app . ': ' . $path);
            }
        }
    }

    /** @return array<string, string> every written file and the hash of its bytes, by path */
    private function generate(string $root, string $app, string $target): array
    {
        $out = sys_get_temp_dir() . '/esdm-bytes-' . bin2hex(random_bytes(6));
        $command = [PHP_BINARY, $root . '/bin/esdmgen', 'generate', $root . '/examples/' . $app, '-o', $out, '--target', $target];
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $app . ': ' . $errors);

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($out, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
                continue;
            }
            $files[substr($file->getPathname(), strlen($out) + 1)] = hash_file('sha256', $file->getPathname());
            unlink($file->getPathname());
        }
        rmdir($out);
        ksort($files);

        return $files;
    }
}
