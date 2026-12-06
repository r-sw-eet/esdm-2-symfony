<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** A worker-side consumer of the event stream: read-model projectors and policies, each with its key and handling function. */
interface EventConsumer
{
    /** Subject filter for the stream ('/' consumes every aggregate). */
    public function subjectRoot(): string;

    /** @return list<string> the store event types it handles; every other one is passed over */
    public function types(): array;
}
