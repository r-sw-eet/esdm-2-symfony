<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** The store gave no answer to a read within the client's read deadline: transient, like an outage. */
final class ReadTimeout extends \RuntimeException
{
}
