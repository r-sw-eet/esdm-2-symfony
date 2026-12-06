<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** A failure a later attempt can get past, such as a command that lost a concurrent write. */
final class TransientFailure extends \RuntimeException
{
}
