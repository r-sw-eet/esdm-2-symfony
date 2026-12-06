<?php

declare(strict_types=1);

namespace App\Shared\Process;

/** The domain refused an emitted command: logged and never retried (0006 §6). */
final class CommandRejected extends \RuntimeException
{
}
