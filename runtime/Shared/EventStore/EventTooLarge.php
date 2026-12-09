<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** The event store refused an event for its size: the command answers 413, and a reaction counts it. */
final class EventTooLarge extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('An event of this command is larger than the event store accepts', 0, $previous);
    }
}
