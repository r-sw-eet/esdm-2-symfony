<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/** What a task returns to run once more after a pause that its subscription neither counts nor shows. */
final readonly class Again
{
    public function __construct(public int $afterMs)
    {
    }
}
