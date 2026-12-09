<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use App\Shared\Subscription\Failure;

use function Amp\async;

/**
 * Group commit: the appends that queue while one batch commits go together into the next, up to
 * APPEND_BATCH in one transaction and one call, each with its own result. One batch is in flight, and the deadline of an
 * append includes its wait for that.
 */
final class AppendQueue
{
    /** PostgreSQL keeps 64 subtransactions of a transaction in memory; every append is one. */
    public const APPEND_BATCH = 32;

    /** @var list<array{0: array<string, mixed>, 1: DeferredFuture<array<string, mixed>|null>, 2: float}> each with its deadline in ms */
    private array $queued = [];
    private bool $flushing = false;

    public function __construct(private readonly EventStore $store)
    {
    }

    /**
     * @param array<string, mixed> $item one append (EventStore::item)
     * @return array<string, mixed>|null its refusal, null once committed
     */
    public function append(array $item): ?array
    {
        $done = new DeferredFuture();
        $this->queued[] = [$item, $done, self::now() + StoreConnection::WRITE_DEADLINE_MS];
        if (!$this->flushing) {
            $this->flushing = true;
            async($this->flush(...))->ignore();
        }

        try {
            return $done->getFuture()->await(new TimeoutCancellation(StoreConnection::WRITE_DEADLINE_MS / 1000));
        } catch (CancelledException $e) {
            $done->getFuture()->ignore();
            // one that was not sent yet never is; one that was may still be stored
            $this->queued = array_values(array_filter($this->queued, static fn (array $q): bool => $q[1] !== $done));

            throw SqlFailure::timeout(sprintf('the event store did not take the append within %d ms', StoreConnection::WRITE_DEADLINE_MS), $e);
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1e6;
    }

    private function flush(): void
    {
        try {
            while ($this->queued !== []) {
                $this->commit(array_splice($this->queued, 0, self::APPEND_BATCH));
            }
        } finally {
            $this->flushing = false;
        }
    }

    /** @param list<array{0: array<string, mixed>, 1: DeferredFuture<array<string, mixed>|null>, 2: float}> $batch */
    private function commit(array $batch): void
    {
        try {
            $results = $this->store->appendBatch(array_column($batch, 0), (int) max(1, ceil(max(array_column($batch, 2)) - self::now())));
        } catch (\Throwable $e) {
            // after a lost answer the batch may be in the store, so only its callers may send it again
            if (count($batch) === 1 || Failure::isTransient($e)) {
                foreach ($batch as [, $done]) {
                    $done->error($e);
                }

                return;
            }
            // the statement as a whole failed (a payload the store refuses): each append answers for itself
            foreach ($batch as $one) {
                $this->commit([$one]);
            }

            return;
        }
        foreach ($batch as $i => [, $done]) {
            $result = $results[$i] ?? null;
            $done->complete(is_array($result) ? $result : null);
        }
    }
}
