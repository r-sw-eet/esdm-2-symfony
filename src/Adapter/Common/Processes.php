<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Rules\Processes as Rules;

/**
 * Emission of proposal 0006: the compiled definitions, an in-process command bus through the app's own
 * kernel, and the process of the worker that runs the process managers (1001 M11).
 */
final class Processes
{
    /**
     * Emits the process of the worker that runs them, when the model has a FEEL process manager.
     *
     * @return list<string> the process managers, by name
     */
    public static function emit(GeneratedProject $project, string $ns, Model $model): array
    {
        $classes = [];
        $names = [];
        foreach ($model->processManagers as $pm) {
            $plan = Rules::plan($pm, $model);
            if ($plan === null) {
                continue;
            }
            $project->add('src/Process/' . ProcessSpec::className($pm) . '.php', ProcessSpec::classSource($ns . '\\Process', $plan));
            $classes[] = ProcessSpec::className($pm);
            $names[] = $pm->name;
        }
        if ($names === []) {
            return [];
        }

        $project->add('src/Shared/Process/ProcessWorkerCommand.php', self::fill($ns, self::WORKER, [
            '__MANAGERS__' => implode(', ', array_map(static fn (string $c): string => 'new \\' . $ns . '\\Process\\' . $c . '()', $classes)),
        ]));

        return $names;
    }

    /** @param array<string, string> $vars */
    private static function fill(string $ns, string $template, array $vars): string
    {
        return strtr($template, ['__NS__' => $ns, ...$vars]);
    }

    private const WORKER = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace __NS__\Shared\Process;

    use __NS__\Shared\Command\Commands;
    use __NS__\Shared\EventStore\EventSchema;
    use __NS__\Shared\EventStore\EventStore;
    use __NS__\Shared\EventStore\EventStream;
    use __NS__\Shared\EventStore\EventTypes;
    use __NS__\Shared\EventStore\StoredEvent;
    use __NS__\Shared\Subscription\Feed;
    use __NS__\Shared\Subscription\MongoSubscriptions;
    use __NS__\Shared\Subscription\Pool;
    use __NS__\Shared\Subscription\Runner;
    use MongoDB\Database;
    use Symfony\Component\Console\Attribute\AsCommand;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    /** The process managers: their feeds, timers and command dispatch on the one runner. */
    #[AsCommand('app:process-managers', 'Run the process managers.')]
    final class ProcessWorkerCommand extends Command
    {
        public function __construct(
            private readonly EventStore $eventStore,
            private readonly EventStream $stream,
            private readonly Commands $commands,
            private readonly MongoSubscriptions $subscriptions,
            private readonly Database $database,
        ) {
            parent::__construct();
        }

        protected function execute(InputInterface $input, OutputInterface $output): int
        {
            $log = static function (string $level, string $line) use ($output): void {
                if ($level !== 'debug' || getenv('LOG_LEVEL') === 'debug') {
                    $output->writeln(strtoupper($level) . ' ' . $line);
                }
            };
            $engine = new Engine([__MANAGERS__], $this->database, $this->commands, $log, fn (): int => $this->eventStore->head());
            $runner = new Runner($engine->subscriptions(static fn (array $event): StoredEvent => EventSchema::decode($event, EventTypes::FIELDS)), $this->subscriptions, $log);
            $engine->attach($runner);
            $work = static fn (array $task): mixed => isset($task['pm']) ? $engine->work($task) : $runner->work($task);
            $runner->run(new Pool(Runner::PROCESSES, $work, (new Feed($this->eventStore, $this->stream))->serve(...)));

            return Command::SUCCESS;
        }
    }

    PHP;
}
