<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

/** A store that counts its requests: `write()` is one reaction's append, sent as it comes. */
final class StoreWrites
{
    /** @var list<string> what the store took, in order */
    public array $stored = [];
    /** every write request, refused ones included */
    public int $requests = 0;
    /** the store answers nothing: every request fails */
    public bool $down = false;
    /** a write the store refuses whenever it comes, and how often it did */
    public ?string $poison = null;
    public int $poisoned = 0;
    /** @var (\Closure(string): \Throwable)|null how the store refuses the poison, a plain failure without it */
    public ?\Closure $refusal = null;
    /** runs right before a write goes out */
    public ?\Closure $beforeWrite = null;

    public function write(string $what): void
    {
        if ($this->beforeWrite !== null) {
            ($this->beforeWrite)($what);
        }
        $this->requests++;
        if ($this->down) {
            throw new \RuntimeException('connection reset by peer');
        }
        if ($what === $this->poison) {
            $this->poisoned++;

            throw $this->refusal?->__invoke($what) ?? new \RuntimeException('the store refuses ' . $what);
        }
        $this->stored[] = $what;
    }
}
