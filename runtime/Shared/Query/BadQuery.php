<?php

declare(strict_types=1);

namespace App\Shared\Query;

/** A request that does not fit the query's parameters (0008 §5): answered with 400. */
final class BadQuery extends \RuntimeException
{
    public string $query = '';

    /** @param string $reason follows the parameter name, unless $whole says it is the whole message */
    public function __construct(
        public readonly string $parameter,
        string $reason,
        public readonly string $errorCode = 'INVALID_PARAMETER',
        bool $whole = false,
    ) {
        parent::__construct($whole ? $reason : sprintf('%s %s', $parameter, $reason));
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return [
            'error' => 'INVALID_INPUT',
            'message' => $this->getMessage(),
            'details' => ['errorCode' => $this->errorCode, 'query' => $this->query, 'parameter' => $this->parameter],
        ];
    }
}
