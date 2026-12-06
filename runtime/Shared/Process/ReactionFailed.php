<?php

declare(strict_types=1);

namespace App\Shared\Process;

/** The manager's own step threw (a condition, an assignment, a timer): it counts toward halting that instance. */
final class ReactionFailed extends \RuntimeException
{
}
