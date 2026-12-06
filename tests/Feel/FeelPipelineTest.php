<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Feel;

use PHPUnit\Framework\TestCase;

/**
 * 0002 full support (nimbus feelPipeline_test): the FEEL pipeline runs in boundary invariants and process
 * manager endsWhen with the same arithmetic gate the admit guards get, so generate aborts on arithmetic over
 * a key or a declared string or boolean state field. Generation runs with the gates on (no --skip-lint).
 */
final class FeelPipelineTest extends TestCase
{
    public function testTheLibraryGeneratesWithItsOwnExpressions(): void
    {
        [$code, $out] = self::generate(static fn (string $text): string => $text);
        self::assertSame(0, $code, $out);
    }

    /** Catches a process manager end condition that does arithmetic on a boolean state field and still compiles. */
    public function testGenerateAbortsWhenEndsWhenArithmeticHitsABooleanStateField(): void
    {
        [$code, $out] = self::generate(static fn (string $text): string => str_replace('condition: state.returned = true', 'condition: state.returned + 1 > 0', $text));
        self::assertNotSame(0, $code);
        self::assertStringContainsString('arithmetic on the boolean field "state.returned"', $out);
    }

    /** Catches a boundary invariant that does arithmetic on a key (text) and still compiles. */
    public function testGenerateAbortsWhenABoundaryInvariantDoesArithmeticOnAKey(): void
    {
        [$code, $out] = self::generate(static fn (string $text): string => str_replace('rule: count(events[type = "loan-renewed"]) <= 2', 'rule: count(events[type = "loan-renewed"]) + loan <= 2', $text));
        self::assertNotSame(0, $code);
        self::assertStringContainsString('arithmetic on the string field "loan"', $out);
    }

    /** Catches a process manager reaction that does arithmetic on a string field of the handled event. */
    public function testGenerateAbortsWhenAProcessReactionDoesArithmeticOnAStringEventField(): void
    {
        [$code, $out] = self::generate(static fn (string $text): string => str_replace('rule: "{ set: { reminder: event.remindAt, deadline: event.dueAt } }"', 'rule: "{ set: { reminder: event.remindAt + 1, deadline: event.dueAt } }"', $text));
        self::assertNotSame(0, $code);
        self::assertStringContainsString('arithmetic on the string field "event.remindAt"', $out);
    }

    /** Catches a 0005 policy mapping value that does arithmetic on a string field of the event. */
    public function testGenerateAbortsWhenAPolicyMappingDoesArithmeticOnAStringEventField(): void
    {
        [$code, $out] = self::generate(static fn (string $text): string => str_replace('{ id: readerId, reason: "unpaid fee" }', '{ id: readerId, reason: readerId + 1 }', $text), 'members.esdm.yaml');
        self::assertNotSame(0, $code);
        self::assertStringContainsString('arithmetic on the string field "readerId"', $out);
    }

    /** Catches a --skip-lint that also skips the generator's own gates, so a gate test through it proves nothing. */
    public function testGenerateWithSkipLintStillRunsTheOwnGates(): void
    {
        [$code, $out] = self::generate(static fn (string $text): string => str_replace('{ id: readerId, reason: "unpaid fee" }', '{ id: readerId, reason: readerId + 1 }', $text), 'members.esdm.yaml', ['--skip-lint']);
        self::assertNotSame(0, $code);
        self::assertStringNotContainsString('Linting model', $out);
        self::assertStringContainsString('arithmetic on the string field "readerId"', $out);
    }

    /**
     * @param \Closure(string): string $edit applied to the named model file
     * @param list<string> $flags
     * @return array{0: int, 1: string} exit code and output
     */
    private static function generate(\Closure $edit, string $file = 'circulation.esdm.yaml', array $flags = []): array
    {
        $root = dirname(__DIR__, 2);
        $dir = sys_get_temp_dir() . '/esdm-feel-gate-' . bin2hex(random_bytes(4));
        mkdir($dir . '/model', 0o777, true);
        foreach (glob($root . '/examples/library/model/*.yaml') ?: [] as $path) {
            $text = (string) file_get_contents($path);
            $changed = basename($path) === $file ? $edit($text) : $text;
            file_put_contents($dir . '/model/' . basename($path), $changed);
        }
        copy($root . '/examples/library/esdmgen.yaml', $dir . '/esdmgen.yaml');
        $process = proc_open([PHP_BINARY, $root . '/bin/esdmgen', 'generate', $dir, '-o', $dir . '/out', '--target', 'symfony-postgres', ...$flags], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($process);
        exec('rm -rf ' . escapeshellarg($dir));

        return [$code, (string) preg_replace('/\s+/', ' ', $out)];
    }
}
