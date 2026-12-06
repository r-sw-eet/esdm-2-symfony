<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** An event a command decided that its own readers would refuse: the command's input is invalid (400 SCHEMA_MISMATCH). */
final class SchemaMismatch extends \InvalidArgumentException
{
    public function __construct(public readonly string $eventType, string $message)
    {
        parent::__construct($message);
    }
}
