<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * The admitted positions of one subscription in feed order (1001 M8): the savable cursor is the last one of the
 * done prefix, so an event still running or stuck holds it before itself.
 */
final class Window
{
    /** @var array<int, array{int, ?string, int}> position, hash and bytes by ticket, in the order admitted */
    private array $open = [];

    /** @var array<int, true> */
    private array $done = [];

    private int $next = 0;
    private int $bytes = 0;

    /** @param array{id: string, hash: string}|null $last */
    public function __construct(private ?int $reached = null, private ?array $last = null)
    {
    }

    public function admit(int $position, ?string $hash = null, int $bytes = 0): int
    {
        $this->open[$this->next] = [$position, $hash, $bytes];
        $this->bytes += $bytes;

        return $this->next++;
    }

    public function done(int $ticket): void
    {
        $this->done[$ticket] = true;
        while ($this->open !== [] && isset($this->done[$first = array_key_first($this->open)])) {
            [$this->reached, $hash, $bytes] = $this->open[$first];
            $this->last = $hash === null ? $this->last : ['id' => (string) $this->reached, 'hash' => $hash];
            $this->bytes -= $bytes;
            unset($this->open[$first], $this->done[$first]);
        }
    }

    public function savable(): ?int
    {
        return $this->reached;
    }

    /** @return array{id: string, hash: string}|null the newest event the cursor has passed that has a hash */
    public function last(): ?array
    {
        return $this->last;
    }

    /** The admitted events from the oldest unfinished one on. */
    public function size(): int
    {
        return count($this->open);
    }

    /** Looked at before an event is taken in, so one of any size gets past. */
    public function full(): bool
    {
        return $this->size() > Runner::WINDOW || $this->bytes >= Runner::WINDOW_BYTES;
    }
}
