<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Symfony;

/** PostgreSQL as the event store: one `eventstore` table in global id order, read models in MongoDB. */
final class PostgresSeam implements StoreSeam
{
    public function name(): string
    {
        return 'symfony-postgres';
    }

    public function description(): string
    {
        return 'Symfony 7 + PostgreSQL event store + MongoDB read models (CQRS, event-sourced, streamed projections).';
    }

    public function slug(): string
    {
        return 'symfony';
    }

    public function runtimeDirectory(): string
    {
        return 'Stores/Postgres';
    }

    public function packages(): array
    {
        // the store server's pool and the feeds run on amphp's client over pecl-pq; boot and ops through PDO
        return ['amphp/postgres' => '^2.2', 'ext-pdo_pgsql' => '*', 'ext-pq' => '*'];
    }

    public function extensions(): array
    {
        return ['pdo_pgsql', 'raphf', 'pq'];
    }

    public function serviceName(): string
    {
        return 'eventstore';
    }

    public function volume(): string
    {
        return 'db-data';
    }

    public function composeService(string $appName): string
    {
        return <<<'YAML'
          eventstore:
            image: postgres:16-alpine
            environment:
              POSTGRES_USER: app
              POSTGRES_PASSWORD: app
              POSTGRES_DB: app
            ports:
              - "5433:5432"
            volumes:
              - db-data:/var/lib/postgresql/data
            restart: unless-stopped
            healthcheck:
              # over TCP: the init-time server answers on the socket only, then restarts
              test: ["CMD-SHELL", "pg_isready -h 127.0.0.1 -U app -d app"]
              # every second while it starts, every 30 s once it answers (Docker Engine 25 or later)
              interval: 30s
              timeout: 5s
              retries: 3
              start_period: 120s
              start_interval: 1s

        YAML;
    }

    public function environment(string $appName): array
    {
        return ['DATABASE_URL' => 'postgresql://app:app@eventstore:5432/app'];
    }

    public function connectionService(): string
    {
        return <<<'YAML'
            App\Shared\EventStore\StoreConnection:
                arguments:
                    $url: '%env(DATABASE_URL)%'
                    $server: '%env(default::EVENTSTORE_SERVER)%'

        YAML;
    }

    public function storeServer(): bool
    {
        return true;
    }
}
