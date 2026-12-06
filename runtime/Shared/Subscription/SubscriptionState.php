<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** Where a subscription stands, as /health, `ops status` and the stored status document name it. */
enum SubscriptionState: string
{
    case Running = 'running';
    case Retrying = 'retrying';
    case Halted = 'halted';
}
