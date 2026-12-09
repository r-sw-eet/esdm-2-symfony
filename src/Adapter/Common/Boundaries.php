<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Boundary;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Rules\Boundaries as Rules;
use Esdm\Generator\Support\Str;

/** Emission helpers for proposal 0007. */
final class Boundaries
{
    /** Adds every compiled boundary and the planner that reads them. */
    public static function emit(GeneratedProject $project, string $ns, Model $model): void
    {
        $plans = Rules::plans($model);
        foreach ($plans as $plan) {
            $ctx = Str::studly($plan['boundary']->boundedContext);
            $project->add(
                'src/' . $ctx . '/Boundary/' . Str::studly($plan['boundary']->name) . 'Boundary.php',
                BoundarySpec::classSource($ns . '\\' . $ctx . '\\Boundary', $plan),
            );
        }
        if ($plans !== []) {
            Runtime::add($project, $ns, 'Shared/Boundary');
        }
    }

    public static function className(string $ns, Boundary $boundary): string
    {
        return $ns . '\\' . Str::studly($boundary->boundedContext) . '\\Boundary\\' . Str::studly($boundary->name) . 'Boundary';
    }

    /** @return list<string> every compiled boundary, fully qualified */
    public static function all(string $ns, Model $model): array
    {
        return array_map(static fn (array $plan): string => self::className($ns, $plan['boundary']), Rules::plans($model));
    }

    /** @return list<Boundary> the compiled boundaries that judge every write of the command (0007 sections 3 and 8) */
    public static function forCommand(Model $model, Aggregate $aggregate, Command $command): array
    {
        return array_values(array_filter(array_column(Rules::plans($model), 'boundary'), static fn (Boundary $b): bool => Rules::judges($b, $aggregate, $command)));
    }

    public static function invariantViolation(string $ns): string
    {
        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$ns}\\Shared;

        /** A write would break an invariant of an aggregate or of a boundary, or lost its races on a boundary (0007 section 6). */
        final class InvariantViolation extends DomainViolation
        {
            public function __construct(
                public readonly string \$command,
                public readonly ?string \$boundary,
                public readonly ?string \$invariant,
                int \$attempts = 0,
            ) {
                parent::__construct(\$invariant !== null
                    ? sprintf('%s breaks %s', \$command, \$invariant) . (\$boundary === null ? '' : ' of ' . \$boundary)
                    : sprintf('%s lost %d concurrent writes on %s', \$command, \$attempts, \$boundary));
            }

            public function errorCode(): string
            {
                return \$this->invariant !== null ? 'INVARIANT_VIOLATION' : 'CONCURRENT_WRITE';
            }

            /** @return array<string, string> */
            public function details(): array
            {
                \$details = ['errorCode' => \$this->errorCode(), 'command' => \$this->command] + (\$this->boundary === null ? [] : ['boundary' => \$this->boundary]);
                if (\$this->invariant !== null) {
                    \$details['invariant'] = \$this->invariant;
                }

                return \$details;
            }
        }

        PHP;
    }
}
