<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter;

use Esdm\Generator\Adapter\SymfonyEventSourcingDb\SymfonyEventSourcingDbAdapter;
use Esdm\Generator\Adapter\SymfonyPostgres\SymfonyPostgresAdapter;

final class AdapterRegistry
{
    /** @var array<string, Adapter> */
    private array $adapters = [];

    /** @var array<string, string> a former target name => the name it goes by now */
    private array $aliases = [];

    public static function withDefaults(): self
    {
        $registry = new self();
        $registry->register(new SymfonyPostgresAdapter());
        $registry->register(new SymfonyEventSourcingDbAdapter());
        $registry->alias(SymfonyPostgresAdapter::FORMER_NAME, 'symfony-postgres');

        return $registry;
    }

    public function register(Adapter $adapter): void
    {
        $this->adapters[$adapter->name()] = $adapter;
    }

    public function alias(string $former, string $name): void
    {
        $this->aliases[$former] = $name;
    }

    public function get(string $name): Adapter
    {
        return $this->adapters[$this->aliases[$name] ?? $name]
            ?? $this->bySlug($name)
            ?? throw new \RuntimeException(sprintf(
                'Unknown target "%s". Available: %s.',
                $name,
                implode(', ', array_keys($this->adapters)),
            ));
    }

    private function bySlug(string $slug): ?Adapter
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->slug() === $slug) {
                return $adapter;
            }
        }

        return null;
    }

    /** @return list<Adapter> */
    public function all(): array
    {
        return array_values($this->adapters);
    }
}
