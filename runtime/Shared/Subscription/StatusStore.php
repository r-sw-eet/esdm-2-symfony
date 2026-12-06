<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * Where every subscription's state lives beside its cursor, so a restart keeps a halt and its count,
 * and the api's /health reads what the worker's processes report.
 *
 * A status: {id, state, event: {id, type}|null, error, attempts, since, transientSince}.
 */
interface StatusStore
{
    /** @param array<string, mixed> $status */
    public function save(array $status): void;

    /** @return array<string, mixed>|null */
    public function load(string $id): ?array;

    /** @return list<array<string, mixed>> */
    public function all(): array;
}
