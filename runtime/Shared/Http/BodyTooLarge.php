<?php

declare(strict_types=1);

namespace App\Shared\Http;

final class BodyTooLarge extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct(sprintf('The request body has more than %d bytes', Body::MAX_BODY_BYTES));
    }
}
