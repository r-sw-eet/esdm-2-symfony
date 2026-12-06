<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** How a failure counts (1002 section 1): retried for ever, refused by the business rule, a wrong setup, or counted. */
enum FailureKind: string
{
    case Transient = 'transient';
    case Refusal = 'refusal';
    case Misconfigured = 'misconfigured';
    case Fatal = 'fatal';
}
