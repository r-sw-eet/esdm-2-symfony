<?php

declare(strict_types=1);

namespace App\Shared\Command;

use App\Shared\Http\Payload;

/** The one way to send a command, whoever sends it: a request, a webhook, a policy or a process manager. */
interface Commands
{
    /**
     * Judges the payload against the input schema of the command and runs it.
     *
     * @param string|null $causation what a reaction sends with it, so that a repeat has one effect
     * @return string the id of the aggregate
     */
    public function route(string $type, Payload $payload, string $correlationId, ?string $causation = null): string;
}
