<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Vectors;

use Esdm\Generator\Tests\Live\App;
use PHPUnit\Framework\TestCase;

/** The generate command over broken and whole models, as a user runs it. */
final class ModelGatesTest extends TestCase
{
    private const RUNNING = 6;

    // blueprint-test: V.model-gates
    public function testABrokenModelIsRefusedByItsRuleAndNothingIsWritten(): void
    {
        $suite = Vectors::load('model-gates');
        $only = getenv('MODEL_GATES') ?: '';
        $cases = array_values(array_filter($suite['cases'], static fn (array $case): bool => $only === '' || preg_match('/' . $only . '/', $case['id']) === 1));
        $answers = $running = [];
        $queue = $cases;
        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < self::RUNNING) {
                $running[count($cases) - count($queue)] = self::start(array_shift($queue));
            }
            foreach ($running as $at => $run) {
                $status = proc_get_status($run['process']);
                if (!$status['running']) {
                    $answers[$at] = self::answer($run, $status['exitcode']);
                    unset($running[$at]);
                }
            }
            usleep(2000);
        }
        ksort($answers);
        Vectors::checkAll(['cases' => $cases] + $suite, array_values($answers));
    }

    /**
     * @param array<string, mixed> $case
     * @return array<string, mixed>
     */
    private static function start(array $case): array
    {
        $dir = App::exampleDir($case['input']['example'], $case['input']['edits']);
        if (isset($case['input']['options'])) {
            file_put_contents($dir . '/esdmgen.yaml', json_encode(['options' => $case['input']['options']]));
        }
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/esdmgen', 'generate', $dir, '--target', 'symfony-postgres', '--skip-lint'];
        if (($case['input']['strict'] ?? false) === true) {
            $command[] = '--strict';
        }
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/out.txt', 'w'], 2 => ['file', $dir . '/out.txt', 'a']], $pipes, $dir);
        self::assertIsResource($process);

        return ['process' => $process, 'dir' => $dir, 'expect' => $case['expect']];
    }

    /**
     * @param array<string, mixed> $run
     * @return array<string, mixed> the expectation when it is met, else what came instead
     */
    private static function answer(array $run, int $code): array
    {
        $expect = $run['expect'];
        $text = (string) preg_replace('/\e\[[0-9;]*m/', '', (string) file_get_contents($run['dir'] . '/out.txt'));
        $written = glob($run['dir'] . '/generated/*/composer.json') !== [];
        App::remove($run['dir']);
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $text)), static fn (string $l): bool => preg_match('/^(error|warning) /', $l) === 1));
        $head = isset($expect['error']) ? 'error ' . $expect['error'] . ': ' : (isset($expect['warning']) ? 'warning ' . $expect['warning'] . ': ' : null);
        $told = $head === null || array_filter($lines, static fn (string $l): bool => str_starts_with($l, $head)
            && array_filter($expect['names'] ?? [], static fn (string $n): bool => !str_contains($l, $n)) === []) !== [];
        $refused = isset($expect['error']);

        return $told && $code === ($refused ? 1 : 0) && $written === !$refused ? $expect : ['code' => $code, 'written' => $written, 'lines' => $lines ?: mb_strimwidth(trim($text), 0, 400)];
    }
}
