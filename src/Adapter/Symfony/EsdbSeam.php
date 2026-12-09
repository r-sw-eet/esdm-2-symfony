<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Symfony;

/** EventSourcingDB as the event store: the SDK over HTTP, subjects and types native to the store. */
final class EsdbSeam implements StoreSeam
{
    /** The local stack's store token: a placeholder that names itself, long enough for a stored data directory. */
    public const LOCAL_TOKEN = 'dev-insecure-token-do-not-use-in-production';

    public function name(): string
    {
        return 'symfony-eventsourcingdb';
    }

    public function description(): string
    {
        return 'Symfony 7 + EventSourcingDB + MongoDB read models (CQRS, event-sourced, streamed projections).';
    }

    public function slug(): string
    {
        return 'symfony-esdb';
    }

    public function runtimeDirectory(): string
    {
        return 'Stores/Esdb';
    }

    public function packages(): array
    {
        return ['ext-curl' => '*', 'ext-sodium' => '*'];
    }

    public function extensions(): array
    {
        return [];
    }

    public function serviceName(): string
    {
        return 'eventstore';
    }

    public function volume(): string
    {
        return 'esdb-data';
    }

    public function composeService(string $secret): string
    {
        return str_replace('__TOKEN__', $secret, <<<'YAML'
          eventstore:
            image: thenativeweb/eventsourcingdb:1.3.0
            command:
              - run
              - --api-token=__TOKEN__
              - --data-directory=/var/lib/esdb
              - --http-enabled
              - --https-enabled=false
            # the events outlive the container, as the read models built from them do
            volumes:
              - esdb-data:/var/lib/esdb
            restart: unless-stopped
            healthcheck:
              test: ["CMD", "eventsourcingdb", "diagnostics", "--url", "http://localhost:3000", "--api-token", "__TOKEN__"]
              # every second while it starts, every 30 s once it answers (Docker Engine 25 or later)
              interval: 30s
              timeout: 5s
              retries: 3
              start_period: 120s
              start_interval: 1s

        YAML);
    }

    public function secret(): array
    {
        return ['name' => 'ESDB_API_TOKEN', 'local' => self::LOCAL_TOKEN];
    }

    public function localService(string $secret): string
    {
        return str_replace('__TOKEN__', $secret, <<<'YAML'
            command:
              - run
              - --api-token=__TOKEN__
              - --data-directory=/var/lib/esdb
              - --http-enabled
              - --https-enabled=false
              - --with-ui
            healthcheck:
              test: ["CMD", "eventsourcingdb", "diagnostics", "--url", "http://localhost:3000", "--api-token", "__TOKEN__"]
            ports:
              - "127.0.0.1:3000:3000"

        YAML);
    }

    public function environment(string $secret): array
    {
        return ['ESDB_URL' => 'http://eventstore:3000', 'ESDB_API_TOKEN' => $secret];
    }

    public function connectionService(): string
    {
        return <<<'YAML'
            App\Shared\EventStore\StoreConnection:
                arguments: ['%env(ESDB_URL)%', '%env(ESDB_API_TOKEN)%']

        YAML;
    }

    public function storeServer(): bool
    {
        return false;
    }
}
