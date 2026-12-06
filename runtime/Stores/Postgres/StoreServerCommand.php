<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:event-store-server', 'Serves the event store calls of this container: one pool, one append queue.')]
final class StoreServerCommand extends Command
{
    public function __construct(private readonly EventStore $eventStore)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $this->eventStore->server();
        if ($path === null) {
            $output->writeln('EVENTSTORE_SERVER names no socket');

            return 64;
        }
        StoreServer::serve($path, $this->eventStore);

        return 0;
    }
}
