<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/** A named rule of a document: FEEL (0002), or prose that no generator compiles. */
final readonly class NamedRule
{
    public function __construct(
        public string $name,
        public string $rule,
        public bool $feel = true,
    ) {
    }
}
