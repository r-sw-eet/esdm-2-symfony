<?php

declare(strict_types=1);

namespace App\Shared\External;

/** A catalog capability with no declared call (0010 W1): it throws instead of doing nothing. */
final class NotWired extends \LogicException
{
}
