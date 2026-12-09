<?php

declare(strict_types=1);

namespace Esdm\Generator\Feel;

/** A FEEL expression failed to lex, parse or bind. */
final class FeelException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $unknownName = false)
    {
        parent::__construct($message);
    }
}
