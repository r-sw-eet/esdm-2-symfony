<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** One task of a lane, until it settles: jobs of one key run in order, jobs of other keys side by side. */
final class Job
{
    public ?float $startedAt = null;
    public float $notBefore = 0.0;

    /**
     * @param array<string, mixed> $task what the process of the pool gets
     * @param \Closure(bool, mixed, ?FailureKind, string): ?int $settled passed, its value, or the kind and text of its failure; a number of ms runs it again after that pause
     * @param (\Closure(): bool)|null $wanted false when it no longer has to run
     * @param \Closure(): bool|null $free false while it must wait for something else than its lane
     */
    public function __construct(
        public readonly string $key,
        public readonly array $task,
        public readonly \Closure $settled,
        public readonly ?\Closure $wanted = null,
        public readonly ?\Closure $free = null,
    ) {
    }
}
