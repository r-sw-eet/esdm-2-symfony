<?php

declare(strict_types=1);

namespace App\Shared\External;

/** An event handler with external calls (0010): what it reads and what it does with one event. */
interface HandlerDefinition
{
    public function name(): string;

    /** @return list<string> the store types of the events it handles */
    public function types(): array;

    public function deliversAtMostOnce(): bool;

    /** @param array<string, mixed> $event the event's data */
    public function handle(array $event): void;
}
