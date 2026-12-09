<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;

/** Empty stores for one test: a database of its own on PostgreSQL and MongoDB, a container of its own for EventSourcingDB. */
final class Stores
{
    private const TOKEN = 'it-token';
    private const WAIT_SECONDS = 30;

    /** @param array<string, string> $env the stores as the environment of an app */
    private function __construct(public readonly string $name, public readonly array $env, private readonly ?string $container)
    {
    }

    public static function fresh(string $target): self
    {
        $name = 'it_' . bin2hex(random_bytes(6));
        $env = ['MONGO_URL' => self::variable('ESDM_IT_MONGO_URL'), 'MONGO_DB' => $name];
        if ($target === App::POSTGRES) {
            $url = self::variable('ESDM_IT_POSTGRES_URL');
            self::postgres()->exec('CREATE DATABASE ' . $name);

            return new self($name, $env + ['DATABASE_URL' => preg_replace('#/[^/]*$#', '/' . $name, str_replace('postgres://', 'postgresql://', $url))], null);
        }
        $container = self::variable('ESDM_IT_PREFIX') . '-esdb-' . $name;
        self::docker('run', '-d', '--name', $container, '-p', '127.0.0.1::3000', 'thenativeweb/eventsourcingdb:1.3.0', 'run', '--api-token=' . self::TOKEN, '--data-directory-temporary', '--http-enabled', '--https-enabled=false');
        $port = substr((string) strrchr(explode("\n", self::docker('port', $container, '3000/tcp'))[0], ':'), 1);
        $url = 'http://127.0.0.1:' . $port;
        $until = microtime(true) + self::WAIT_SECONDS;
        while (@file_get_contents($url . '/api/v2/system/ping') === false) {
            if (microtime(true) > $until) {
                throw new \RuntimeException('EventSourcingDB did not start');
            }
            usleep(50_000);
        }

        return new self($name, $env + ['ESDB_URL' => $url, 'ESDB_API_TOKEN' => self::TOKEN], $container);
    }

    public function drop(): void
    {
        (new Manager($this->env['MONGO_URL']))->executeCommand($this->env['MONGO_DB'], new Command(['dropDatabase' => 1]));
        if ($this->container === null) {
            self::postgres()->exec('DROP DATABASE IF EXISTS ' . $this->name . ' WITH (FORCE)');
        } else {
            self::docker('rm', '-f', '-v', $this->container);
        }
    }

    public static function variable(string $name): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? throw new \RuntimeException($name . ' is not set: run scripts/test.sh') : $value;
    }

    private static function postgres(): \PDO
    {
        $url = (array) parse_url(self::variable('ESDM_IT_POSTGRES_URL'));

        return new \PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $url['host'], $url['port'], substr((string) $url['path'], 1)), (string) $url['user'], (string) $url['pass']);
    }

    private static function docker(string ...$arguments): string
    {
        exec('docker ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $lines, $code);

        return $code === 0 ? implode("\n", $lines) : throw new \RuntimeException(implode("\n", $lines));
    }
}
