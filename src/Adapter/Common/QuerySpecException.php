<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

/** A query or read model breaks a validation rule of proposal 0008 or 0009; generation stops. */
final class QuerySpecException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $rule)
    {
        parent::__construct(sprintf('[%s] %s', $rule, $message));
    }
}
