<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Subscription\SubscriptionState;
use App\Shared\EventStore\EventStore;
use App\Shared\Process\MongoProcessStore;
use App\Shared\Subscription\Failure;
use MongoDB\Database;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The repair CLI (1001 M16), the same in every generator: `status [--alive]`, `retry <id>`,
 * `skip <id> <event>`, `retry-instance <pm> <instance>`, `skip-instance <pm> <instance> <command>`.
 * Every answer is one JSON document; it talks to the stores only, never to a running process.
 */
#[AsCommand('app:ops', 'Show and repair halted subscriptions and process instances.')]
final class OpsCommand extends Command
{
    public const HALTED = 1;
    public const UNKNOWN = 2;
    public const STORE = 3;
    public const USAGE = 64;

    /** Where the critical lines of a repair go: stderr, beside the JSON answer on stdout. */
    private ?OutputInterface $errors = null;

    private const USAGE_TEXT = 'usage: ops status [--alive] | retry <subscription> | skip <subscription> <eventId> | retry-instance <pm> <instance> | skip-instance <pm> <instance> <commandId>';

    public function __construct(
        private readonly StatusBoard $board,
        private readonly EventStore $eventStore,
        private readonly Database $database,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::OPTIONAL, 'status, retry, skip, retry-instance or skip-instance')
            ->addArgument('arguments', InputArgument::IS_ARRAY, 'the subscription or process id, the event, instance or command')
            ->addOption('alive', null, InputOption::VALUE_NONE, 'only whether the worker runs its lanes');
    }

    /** An option or argument the CLI does not know is a usage error (64), as in the family, not the console's 1. */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->mergeApplicationDefinition();
            $input->bind($this->getDefinition());
        } catch (ConsoleException) {
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln(self::USAGE_TEXT);

            return self::USAGE;
        }

        return parent::run($input, $output);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        $args = array_values(array_map('strval', (array) $input->getArgument('arguments')));
        $arity = ['status' => 0, 'retry' => 1, 'skip' => 2, 'retry-instance' => 2, 'skip-instance' => 3][$action] ?? null;
        if ($arity === null || count($args) !== $arity || ($input->getOption('alive') && $action !== 'status')) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln(self::USAGE_TEXT);

            return self::USAGE;
        }
        $this->errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $answer = static function (array $body, int $code) use ($output): int {
            $output->writeln((string) json_encode($body, JSON_UNESCAPED_SLASHES));

            return $code;
        };
        if ($input->getOption('alive')) {
            // liveness only: a halt never fails it, and it asks no store
            $beat = Heartbeat::last();

            return $answer(['alive' => Heartbeat::alive(), 'beat' => $beat === null ? null : gmdate('Y-m-d\TH:i:s\Z', $beat)], Heartbeat::alive() ? 0 : 1);
        }
        try {
            return match ($action) {
                'status' => $this->opsStatus($answer),
                'retry' => $this->opsRetry($args[0], $answer),
                'skip' => $this->opsSkip($args[0], $args[1], $answer),
                'skip-instance' => $this->opsSkipInstance($args[0], $args[1], $args[2] ?? null, $answer),
                default => $this->opsRetryInstance($args[0], $args[1], $answer),
            };
        } catch (\Throwable $e) {
            return $answer(['error' => Failure::isConfiguration($e) ? 'MISCONFIGURED' : 'STORE_UNAVAILABLE', 'message' => Failure::describe($e)], self::STORE);
        }
    }

    private function opsStatus(\Closure $answer): int
    {
        $subscriptions = $this->board->statuses();
        $report = Health::report(['eventStore' => ($this->eventStore->startPing(Health::DEADLINE_MS))() ? 'OK' : 'ERROR', 'readStore' => 'OK'], $subscriptions, $this->board->haltedProcesses(null));
        $report = ['status' => $report['status'], 'subscriptions' => array_map(Health::entry(...), $subscriptions)] + $report;
        $troubled = $report['haltedSubscriptions'] !== [] || $report['haltedProcesses'] !== [] || $report['degraded'] !== [];

        return $answer($report, $troubled ? self::HALTED : 0);
    }

    private function opsRetry(string $id, \Closure $answer): int
    {
        $status = $this->known($id);
        if ($status === null) {
            return $answer(['error' => 'UNKNOWN_SUBSCRIPTION', 'message' => 'no subscription ' . $id], self::UNKNOWN);
        }
        if ($status['state'] !== SubscriptionState::Halted->value || !$this->board->cursors()->retry($id)) {
            return $answer(['error' => 'NOT_HALTED', 'message' => $id . ' is ' . $status['state']], self::HALTED);
        }

        return $answer(['retried' => $id, 'event' => $status['event']], 0);
    }

    private function opsSkip(string $id, string $eventId, \Closure $answer): int
    {
        $status = $this->known($id);
        if ($status === null) {
            return $answer(['error' => 'UNKNOWN_SUBSCRIPTION', 'message' => 'no subscription ' . $id], self::UNKNOWN);
        }
        if ($status['state'] !== SubscriptionState::Halted->value) {
            return $answer(['error' => 'NOT_HALTED', 'message' => $id . ' is ' . $status['state']], self::HALTED);
        }
        // a failed read has no event to pass over
        if (($status['event']['id'] ?? null) !== $eventId || ($status['event']['type'] ?? null) === 'read-after' || !$this->board->cursors()->skip($id, $eventId)) {
            return $answer(['error' => 'WRONG_EVENT', 'message' => sprintf('%s is halted on event %s', $id, (string) ($status['event']['id'] ?? '?'))], self::HALTED);
        }
        $this->errors?->writeln(sprintf('CRITICAL Subscription %s skips event %s by ops skip', $id, $eventId));

        return $answer(['skipped' => $id, 'event' => $status['event']], 0);
    }

    private function opsRetryInstance(string $pm, string $key, \Closure $answer): int
    {
        return $this->instance(false, $pm, $key, null, $answer);
    }

    private function opsSkipInstance(string $pm, string $key, ?string $target, \Closure $answer): int
    {
        return $this->instance(true, $pm, $key, $target, $answer);
    }

    private function instance(bool $skip, string $pm, string $key, ?string $target, \Closure $answer): int
    {
        $manager = $this->board->manager($pm);
        if ($manager === null) {
            return $answer(['error' => 'UNKNOWN_PROCESS', 'message' => 'no process manager ' . $pm], self::UNKNOWN);
        }
        $store = new MongoProcessStore($this->database);
        $instance = $store->load($manager, $key);
        if ($instance === null) {
            return $answer(['error' => 'UNKNOWN_INSTANCE', 'message' => sprintf('%s has no instance %s', $pm, $key)], self::UNKNOWN);
        }
        if (!($instance['halted'] ?? false)) {
            return $answer(['error' => 'NOT_HALTED', 'message' => sprintf('%s %s is not halted', $pm, $key)], self::HALTED);
        }
        $halt = MongoProcessStore::haltedOn($instance);
        if ($skip && $target !== ($halt['command']['id'] ?? $halt['event']['id'] ?? null)) {
            return $answer(['error' => $halt['command'] !== null ? 'WRONG_COMMAND' : 'WRONG_EVENT', 'message' => sprintf('%s %s is halted on %s', $pm, $key, (string) ($halt['command']['id'] ?? $halt['event']['id'] ?? '?'))], self::HALTED);
        }
        $skip ? $store->skipInstance($manager, $key) : $store->retryInstance($manager, $key);
        $waiting = count(($store->load($manager, $key) ?? [])['inbox'] ?? []);
        if ($skip) {
            $this->errors?->writeln(sprintf('CRITICAL %s instance %s skips %s by ops skip-instance', $pm, $key, (string) $target));

            return $answer(['skipped' => $pm, 'instance' => $key, 'command' => $halt['command'], 'event' => $halt['event'], 'inbox' => $waiting], 0);
        }

        return $answer(['retried' => $pm, 'instance' => $key, 'inbox' => $waiting], 0);
    }

    /** @return array<string, mixed>|null the stored status of a subscription the app runs */
    private function known(string $id): ?array
    {
        foreach ($this->board->statuses() as $status) {
            if ($status['id'] === $id) {
                return $status;
            }
        }

        return null;
    }
}
