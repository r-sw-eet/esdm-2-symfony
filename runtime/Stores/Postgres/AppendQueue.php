<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use Amp\DeferredFuture;

use function Amp\async;

/**
 * Group commit: the appends that queue while one batch commits go together into the next, up to
 * APPEND_BATCH in one transaction and one call, each with its own result. One batch is in flight.
 */
final class AppendQueue
{
    /** PostgreSQL keeps 64 subtransactions of a transaction in memory; every append is one. */
    public const APPEND_BATCH = 32;

    /** @var list<array{0: array<string, mixed>, 1: DeferredFuture<array<string, mixed>|null>}> */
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
        $this->queued[] = [$item, $done];
        if (!$this->flushing) {
            $this->flushing = true;
            async($this->flush(...))->ignore();
        }

        return $done->getFuture()->await();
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

    /** @param list<array{0: array<string, mixed>, 1: DeferredFuture<array<string, mixed>|null>}> $batch */
    private function commit(array $batch): void
    {
        try {
            $results = $this->store->appendBatch(array_column($batch, 0));
        } catch (\Throwable $e) {
            if (count($batch) === 1) {
                $batch[0][1]->error($e);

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
