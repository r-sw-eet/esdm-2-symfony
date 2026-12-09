<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/** The messages of the gates; each begins with the code of its rule, such as `0007 E2: `. */
final class Findings
{
    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    public function __construct(public array $errors = [], public array $warnings = [])
    {
    }

    public function error(string $message): void
    {
        $this->errors[] = $message;
    }

    public function warning(string $message): void
    {
        $this->warnings[] = $message;
    }

    public function add(self $other): void
    {
        $this->errors = array_values(array_unique([...$this->errors, ...$other->errors]));
        $this->warnings = array_values(array_unique([...$this->warnings, ...$other->warnings]));
    }
}
