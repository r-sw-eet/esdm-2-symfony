<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Symfony;

/**
 * What differs between the two event stores of the Symfony target (1001 M1): the store's own runtime
 * files, its compose service, how the roles reach it, and its packages. Everything else is one emitter.
 */
interface StoreSeam
{
    public function name(): string;

    public function description(): string;

    public function slug(): string;

    /** The directory under runtime/ that holds this store's EventStore, EventStream and StoreConnection. */
    public function runtimeDirectory(): string;

    /** @return array<string, string> composer requirements besides the shared ones */
    public function packages(): array;

    /** @return list<string> PHP extensions the image installs besides the shared ones */
    public function extensions(): array;

    /** The compose service of the store, indented as a service under `services:`. */
    public function composeService(string $appName): string;

    public function serviceName(): string;

    /** The volume the store keeps its data in. */
    public function volume(): string;

    /** @return array<string, string> environment of both roles to reach the store */
    public function environment(string $appName): array;

    /** The services.yaml entry of StoreConnection. */
    public function connectionService(): string;

    /** Whether each container runs a store server that pools the store calls of all its processes. */
    public function storeServer(): bool;
}
