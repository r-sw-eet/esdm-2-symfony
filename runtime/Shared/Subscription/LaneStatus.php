<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * The status store a lane's rule writes to: the lane hands each status to the subscription's own
 * process, which writes the one status, and reads the stored one directly.
 */
final class LaneStatus implements StatusStore
{
    /** @param \Closure(array<string, mixed>): void $tell sends a message to the parent and waits until it took it */
    public function __construct(private readonly StatusStore $store, private readonly \Closure $tell)
    {
    }

    public function save(array $status): void
    {
        ($this->tell)(['kind' => 'status', 'id' => (string) $status['id'], 'status' => $status]);
    }

    public function load(string $id): ?array
    {
        return $this->store->load($id);
    }

    public function all(): array
    {
        return $this->store->all();
    }
}
