<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/** A command reference of a document, with a boundary in place of the aggregate for a command bound to one. */
final readonly class CommandRef
{
    public function __construct(
        public string $boundedContext,
        public string $aggregate,
        public string $command,
        public ?string $boundary = null,
    ) {
    }
}
