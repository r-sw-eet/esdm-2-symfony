<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** An event of a type a subscription handles that cannot be read: a failed attempt, never a skip. */
final class UndecodableEvent extends \RuntimeException
{
}
