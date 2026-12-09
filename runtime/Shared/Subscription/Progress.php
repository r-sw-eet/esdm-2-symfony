<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\EventStore\StoredEvent;

/** Where the runner stands with one subscription. */
final class Progress
{
    /** Null before it begins and while it waits for the repair of its halt. */
    public ?Window $window = null;
    public ?int $saved = null;
    /** The position up to which the feed has been read. */
    public ?int $read = null;
    /** @var array{id: string, hash: string}|null the newest event read that has a hash */
    public ?array $readLast = null;
    /** @var list<array<string, mixed>> read, not yet queued */
    public array $pending = [];
    public int $pendingBytes = 0;
    /** @var array{0: StoredEvent, 1: ?string}|null the first pending event and its lane key once it is decoded */
    public ?array $decoded = null;
    /** @var list<string> the events `ops skip` named that the saved cursor has not passed */
    public array $skipped = [];
    /** The ticket of the first pending event once it is admitted, and how often it failed there. */
    public ?int $ticket = null;
    public int $tries = 0;
    public int $inFlight = 0;
    /** @var array<string, int> the queued events of each key in work */
    public array $keys = [];
    public float $notBefore = 0.0;
    public int $readTries = 0;
    /** @var array{id: string, type: string}|null */
    public ?array $readFailed = null;
    public bool $readHalted = false;
    /** An event halted it: what runs is finished, and nothing starts. */
    public bool $eventHalted = false;
    public bool $waits = false;

    public function __construct(public readonly Subscription $of)
    {
    }

    /** @param array{position: ?int, last: array{id: string, hash: string}|null, skipped: list<string>} $stored */
    public function begin(array $stored): void
    {
        $this->window = new Window($stored['position'], $stored['last']);
        $this->saved = $this->read = $stored['position'];
        $this->readLast = $stored['last'];
        $this->skipped = $stored['skipped'];
        $this->drop();
        $this->readFailed = null;
        $this->tries = $this->readTries = 0;
        $this->notBefore = 0.0;
        $this->readHalted = $this->eventHalted = $this->waits = false;
    }

    public function halted(): bool
    {
        return $this->readHalted || $this->eventHalted;
    }

    /** @param array<string, mixed> $event */
    public function add(array $event): void
    {
        $this->pending[] = $event;
        $this->pendingBytes += (int) ($event['bytes'] ?? 0);
    }

    /** The first pending event is queued or passed over. */
    public function taken(): void
    {
        $this->pendingBytes -= (int) (array_shift($this->pending)['bytes'] ?? 0);
        $this->ticket = $this->decoded = null;
        $this->tries = 0;
    }

    /** The pending events come again from the cursor. */
    public function drop(): void
    {
        $this->pending = [];
        $this->pendingBytes = 0;
        $this->ticket = $this->decoded = null;
    }

    /** Whether it takes what the feed reads next. */
    public function reads(): bool
    {
        return $this->window !== null && !$this->halted() && count($this->pending) < Feed::PAGE && $this->pendingBytes < Feed::PAGE_BYTES;
    }
}
