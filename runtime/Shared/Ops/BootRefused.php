<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/** A role cannot start on this configuration; it exits non-zero instead of retrying. */
final class BootRefused extends \RuntimeException
{
}
