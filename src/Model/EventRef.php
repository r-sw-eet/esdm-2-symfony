<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/** An event reference of a document; a free-standing event is in the unit of its context. */
final readonly class EventRef
{
    public function __construct(
        public string $boundedContext,
        public string $aggregate,
        public string $event,
    ) {
    }

    public function names(Event $event): bool
    {
        return $this->boundedContext === $event->boundedContext && $this->aggregate === $event->aggregate && $this->event === $event->name;
    }
}
