<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R6-5: every generated modules.json names the generator version and the blueprint it implements. */
final class ModulesVersionTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function targets(): iterable
    {
        yield 'pg' => ['symfony-postgres'];
        yield 'esdb' => ['symfony-eventsourcingdb'];
    }

    #[DataProvider('targets')]
    public function testR6_5ModulesJsonNamesGeneratorVersionAndBlueprint(string $target): void
    {
        $root = dirname(__DIR__, 2);
        $out = sys_get_temp_dir() . '/esdm-version-' . bin2hex(random_bytes(6));
        $command = [PHP_BINARY, $root . '/bin/esdmgen', 'generate', $root . '/examples/todo', '-o', $out, '--target', $target, '--skip-lint'];
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);

        try {
            $written = glob($out . '/*/modules.json') ?: [];
            self::assertCount(1, $written);
            $document = json_decode((string) file_get_contents($written[0]), true, 64, JSON_THROW_ON_ERROR);
            $manifest = json_decode((string) file_get_contents($root . '/composer.json'), true, 16, JSON_THROW_ON_ERROR);
            self::assertIsArray($document);
            self::assertIsArray($manifest);
            self::assertSame($manifest['version'], $document['generatorVersion'] ?? null);
            self::assertSame('0.3.0', $document['blueprint'] ?? null);
            self::assertMatchesRegularExpression('/^0\.3\.\d+$/', (string) $document['generatorVersion'], 'major.minor follows the blueprint');
            $keys = array_keys($document);
            self::assertSame(['generator', 'generatorVersion', 'blueprint'], array_slice($keys, (int) array_search('generator', $keys, true), 3));
        } finally {
            exec('rm -rf ' . escapeshellarg($out));
        }
    }
}
