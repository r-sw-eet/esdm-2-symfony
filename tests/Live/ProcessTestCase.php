<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

/** A test of the process manager `loan-watch` of the library app, with the functions of process.php at hand. */
abstract class ProcessTestCase extends LiveTestCase
{
    protected const PROCESS = self::KIT . <<<'PHP'
    use const Kit\{CHARGE, DUE, HALT, HELD, OPENED, OVERDUE, RENEWED, RETURNED};
    use function Kit\{aside, base, dispatch, engine, event, handle, hooks, inbox, instances, loseWrites, record, records, startEngine, tick};

    PHP . "\nrequire_once dirname((new ReflectionFunction('Kit\\\\kernel'))->getFileName()) . '/process.php';\n";

    protected const HALTED = ['error' => 'x', 'command' => null, 'event' => ['id' => '1', 'type' => 'library.loan.loan-renewed'], 'attempts' => 3, 'since' => '2026-01-01T00:00:00.000Z'];

    /** @param list<array{file: string, from?: ?string, to?: string, drop?: bool}> $edits */
    protected static function process(string $target, string $body, mixed $input = null, string $example = 'library', array $edits = []): mixed
    {
        $got = null;
        self::withApp($target, static function (App $app) use ($body, $input, &$got): void {
            $got = $app->ask(self::PROCESS . $body, $input);
        }, $example, $edits);

        return $got;
    }
}
