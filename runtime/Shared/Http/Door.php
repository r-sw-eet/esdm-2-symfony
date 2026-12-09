<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Shared\Errors;
use App\Shared\EventStore\Write;
use App\Shared\Values\Values;

/** What a command asks of a sender from outside beyond its input schema: the limits of its values and of a new id. */
final readonly class Door
{
    /** Of an id that names a new aggregate. */
    public const MAX_ID_CHARS = 200;

    /**
     * @param array<string, array<string, mixed>> $rules by field, as the model states them
     * @param list<string> $open the fields that hold any value
     * @param ?string $newId the field that names the aggregate a create makes
     */
    public function __construct(private array $rules = [], private array $open = [], private ?string $newId = null)
    {
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed> the fields with their instants in UTC
     * @throws InvalidInput
     */
    public function judged(array $fields): array
    {
        $issues = [];
        foreach ($this->open as $name) {
            $refused = array_key_exists($name, $fields) ? Values::unkept($fields[$name]) : null;
            if ($refused !== null) {
                $issues[] = ['path' => ['data', $name], 'message' => $refused];
            }
        }
        foreach ($this->rules as $name => $rule) {
            if (array_key_exists($name, $fields)) {
                $fields[$name] = Values::judge($rule, $fields[$name], ['data', $name], $issues);
            }
        }
        if ($issues !== []) {
            throw Errors::invalidInput($issues);
        }
        $id = $this->newId === null ? null : ($fields[$this->newId] ?? null);
        if (is_string($id) && mb_strlen(Write::assertSafeId($id), 'UTF-8') > self::MAX_ID_CHARS) {
            throw Errors::idTooLong(self::MAX_ID_CHARS);
        }

        return $fields;
    }
}
