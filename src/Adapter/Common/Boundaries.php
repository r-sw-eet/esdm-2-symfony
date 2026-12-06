<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Support\Str;

/** Emission helpers for proposal 0007. */
final class Boundaries
{
    /** Adds every FEEL boundary class and the 409 it raises; false when the model has none. */
    public static function emit(GeneratedProject $project, string $ns, Model $model): bool
    {
        $any = false;
        foreach ($model->boundaries as $boundary) {
            if (!$boundary->feel) {
                continue;
            }
            $ctx = Str::studly($boundary->boundedContext);
            $project->add(
                'src/' . $ctx . '/Boundary/' . Str::studly($boundary->name) . 'Boundary.php',
                BoundarySpec::classSource($ns . '\\' . $ctx . '\\Boundary', $boundary, $model),
            );
            $any = true;
        }
        if ($any) {
            $project->add('src/Shared/InvariantViolation.php', self::invariantViolation($ns));
            Runtime::add($project, $ns, 'Shared/Boundary');
        }

        return $any;
    }

    /** @return list<string> every FEEL boundary class, fully qualified */
    public static function all(string $ns, Model $model): array
    {
        $out = [];
        foreach ($model->boundaries as $boundary) {
            if ($boundary->feel) {
                $out[] = $ns . '\\' . Str::studly($boundary->boundedContext) . '\\Boundary\\' . Str::studly($boundary->name) . 'Boundary';
            }
        }

        return $out;
    }

    /**
     * The boundary classes that check a write of this command's events (0007 §3).
     *
     * @return list<string> fully qualified class names
     */
    public static function forCommand(string $ns, Model $model, Aggregate $aggregate, Command $command): array
    {
        $out = [];
        foreach ($command->publishes as $event) {
            foreach ($model->boundariesFor($aggregate->boundedContext, $aggregate->name, $event) as $boundary) {
                $out[] = $ns . '\\' . Str::studly($boundary->boundedContext) . '\\Boundary\\' . Str::studly($boundary->name) . 'Boundary';
            }
        }

        return array_values(array_unique($out));
    }

    private static function invariantViolation(string $ns): string
    {
        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$ns}\\Shared;

        /** A write would break an invariant of a consistency boundary, or lost three races on it (0007 §6). */
        final class InvariantViolation extends DomainViolation
        {
            public function __construct(
                public readonly string \$command,
                public readonly string \$boundary,
                public readonly ?string \$invariant,
            ) {
                parent::__construct(\$invariant !== null
                    ? sprintf('%s breaks %s of %s', \$command, \$invariant, \$boundary)
                    : sprintf('%s lost 3 concurrent writes on %s', \$command, \$boundary));
            }

            public function errorCode(): string
            {
                return \$this->invariant !== null ? 'INVARIANT_VIOLATION' : 'CONCURRENT_WRITE';
            }

            /** @return array<string, string> */
            public function details(): array
            {
                \$details = ['errorCode' => \$this->errorCode(), 'command' => \$this->command, 'boundary' => \$this->boundary];
                if (\$this->invariant !== null) {
                    \$details['invariant'] = \$this->invariant;
                }

                return \$details;
            }
        }

        PHP;
    }
}
