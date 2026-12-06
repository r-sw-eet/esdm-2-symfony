<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\GeneratedProject;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Support\Str;

/**
 * Emission of proposal 0006: the compiled definitions, an in-process command bus through the app's own
 * kernel, and the lane that runs the process managers and the outbound handlers (1001 M11).
 */
final class Processes
{
    /**
     * Emits the lane when the model has a FEEL process manager or an event handler with an external
     * call.
     *
     * @param list<string> $handlers handler classes in `<ns>\\External`
     * @return list<string> the process managers, by name
     */
    public static function emit(GeneratedProject $project, string $ns, Model $model, array $handlers = []): array
    {
        $managers = ProcessSpec::compiled($model);
        if ($managers === [] && $handlers === []) {
            return [];
        }
        $classes = [];
        $names = [];
        foreach ($managers as $pm) {
            $project->add('src/Process/' . ProcessSpec::className($pm) . '.php', ProcessSpec::classSource($ns . '\\Process', $pm, $model));
            $classes[] = ProcessSpec::className($pm);
            $names[] = $pm->name;
        }
        Runtime::add($project, $ns, 'Shared/External');

        $routes = [];
        foreach (ProcessSpec::emittedCommands($model) as $emit) {
            $routes[] = '        ' . var_export($emit['command'], true) . ' => ' . var_export('/' . $emit['boundedContext'] . '/' . $emit['command'], true) . ',';
        }
        $project->add('src/Shared/Process/KernelCommandBus.php', self::fill($ns, self::KERNEL_BUS, ['__ROUTES__' => implode("\n", $routes)]));
        $project->add('src/Shared/Process/ProcessWorkerCommand.php', self::fill($ns, self::WORKER, [
            '__MANAGERS__' => implode(', ', array_map(static fn (string $c): string => 'new \\' . $ns . '\\Process\\' . $c . '()', $classes)),
            '__HANDLER_PARAMS__' => implode('', array_map(static fn (string $c): string => "\n        private readonly \\" . $ns . '\\External\\' . $c . ' $' . lcfirst($c) . ',', $handlers)),
            '__HANDLERS__' => implode(', ', array_map(static fn (string $c): string => '$this->' . lcfirst($c), $handlers)),
        ]));

        return $names;
    }

    /** @param array<string, string> $vars */
    private static function fill(string $ns, string $template, array $vars): string
    {
        return strtr($template, ['__NS__' => $ns, ...$vars]);
    }

    private const KERNEL_BUS = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace __NS__\Shared\Process;

    use __NS__\Shared\Errors;
    use __NS__\Shared\Subscription\Causation;
    use __NS__\Shared\Subscription\Failure;
    use __NS__\Shared\Subscription\TransientFailure;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpKernel\HttpKernelInterface;

    /** Sends an emitted command through the app's own HTTP route, so it meets every check a client's does. */
    final class KernelCommandBus implements CommandBus
    {
        private const ROUTES = [
    __ROUTES__
        ];

        public function __construct(private readonly HttpKernelInterface $kernel)
        {
        }

        public function dispatch(string $command, array $payload, string $commandId): void
        {
            $path = self::ROUTES[$command] ?? throw new \LogicException('no route for ' . $command);
            $request = Request::create($path, 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_COMMAND_ID' => $commandId,
                'HTTP_X_CORRELATION_ID' => $commandId,
            ], (string) json_encode($payload));
            // the command id is the same on every replay of its reaction, so it names what caused the command
            $request->attributes->set(Causation::ATTRIBUTE, $commandId);
            $response = $this->kernel->handle($request, HttpKernelInterface::SUB_REQUEST, false);
            $status = $response->getStatusCode();
            // a lost race is not a refusal: the command stays in the outbox and goes out again
            $code = json_decode((string) $response->getContent(), true)['details']['errorCode'] ?? null;
            if ($status === 409 && in_array($code, ['CONCURRENCY_CONFLICT', 'CONCURRENT_WRITE'], true)) {
                throw new TransientFailure(sprintf('%s lost a concurrent write: %s', $command, (string) $response->getContent()));
            }
            // the business rule says no: final after one send; the command itself refused counts as an attempt
            if ($status === 409 && in_array($code, Failure::DOMAIN_REFUSALS, true) && !$response->headers->has(Errors::REFUSAL_HEADER)) {
                throw new CommandRejected(sprintf('%d %s', $status, (string) $response->getContent()));
            }
            if ($status >= 400 && $status < 500) {
                throw new \RuntimeException(sprintf('%s %s refused: %d %s', $command, $commandId, $status, (string) $response->getContent()));
            }
            if ($status >= 500) {
                throw new \RuntimeException(sprintf('%s answered %d', $command, $status));
            }
        }
    }

    PHP;

    private const WORKER = <<<'PHP'
    <?php

    declare(strict_types=1);

    namespace __NS__\Shared\Process;

    use __NS__\Shared\External\HandlerRunner;
    use __NS__\Shared\Subscription\FailureRule;
    use __NS__\Shared\Subscription\MongoSubscriptions;
    use __NS__\Shared\Subscription\Registry;
    use Symfony\Component\Console\Attribute\AsCommand;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    /** The lane of the process managers and the outbound handlers: feeds, timers and command dispatch. */
    #[AsCommand('app:process-managers', 'Run the process managers and the outbound handlers.')]
    final class ProcessWorkerCommand extends Command
    {
        public function __construct(
            private readonly MongoProcessStore $store,
            private readonly StoreEventFeed $feed,
            private readonly KernelCommandBus $bus,
            private readonly MongoSubscriptions $subscriptions,__HANDLER_PARAMS__
        ) {
            parent::__construct();
        }

        protected function execute(InputInterface $input, OutputInterface $output): int
        {
            $log = static function (string $line) use ($output): void {
                $output->writeln('[process] ' . $line);
            };
            $rule = new FailureRule(new Registry($this->subscriptions));
            $runner = new ProcessRunner($this->store, $this->feed, $this->bus, [__MANAGERS__], $this->subscriptions, $log, $rule);
            $handlers = new HandlerRunner($this->feed, [__HANDLERS__], $this->subscriptions, $log, $rule);
            // the dispatch slots are forked before any store connection opens
            $runner->forkDispatches();
            $runner->start();
            $handlers->start();
            while (true) {
                \__NS__\Shared\Ops\Telemetry::exportIfDue();
                if ($runner->tick() + $handlers->tick() === 0) {
                    $idle = $runner->untilDueMs(self::TICK_MS);
                    if ($runner->dispatching()) {
                        $runner->collect($idle);
                    } else {
                        $this->wait($idle);
                    }
                }
            }
        }

        /** The safety poll: the outbox is looked at this often, a timer at its due time, new events sooner. */
        private const TICK_MS = 250;

        /** An idle lane waits for the store's next event or the next due timer; a store that is away is the next pass's failure. */
        private function wait(int $ms): void
        {
            if ($ms <= 0) {
                return;
            }
            try {
                $this->feed->wait($ms);
            } catch (\Throwable) {
                usleep($ms * 1000);
            }
        }
    }

    PHP;
}
