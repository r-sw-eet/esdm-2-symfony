<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/** A role cannot start; it ends with the code of this exception instead of trying again. */
final class BootRefused extends \RuntimeException
{
}
