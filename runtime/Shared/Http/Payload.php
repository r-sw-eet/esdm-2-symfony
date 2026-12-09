<?php

declare(strict_types=1);

namespace App\Shared\Http;

use App\Shared\Errors;
use App\Shared\EventStore\EventSchema;
use App\Shared\EventStore\Json;

/** The body of a command request, read once and judged against the input schema of the command. */
final readonly class Payload
{
    /** The body itself is level 1. The parser stops there, so no check can go deeper. */
    public const MAX_BODY_DEPTH = 100;

    private function __construct(private mixed $value, private bool $outside, private ?string $refused = null)
    {
    }

    /** @param array<string, mixed> $data what a reaction sends */
    public static function of(array $data): self
    {
        return new self($data === [] ? new \stdClass() : $data, false);
    }

    /** @param array<string, mixed> $data what a webhook sends: judged like a request */
    public static function outside(array $data): self
    {
        return new self($data === [] ? new \stdClass() : $data, true);
    }

    /** @throws InvalidInput for a body that is empty or not JSON */
    public static function read(string $body): self
    {
        try {
            // the parser counts the values inside the innermost list as a level of their own
            return new self(Json::decode($body, self::MAX_BODY_DEPTH + 1), true);
        } catch (\JsonException $e) {
            return match ($e->getCode()) {
                JSON_ERROR_DEPTH => new self(null, true, sprintf('is nested deeper than %d levels', self::MAX_BODY_DEPTH)),
                // a key that starts with NUL, which PHP objects cannot hold
                JSON_ERROR_INVALID_PROPERTY_NAME => new self(null, true, 'holds a NUL character'),
                default => throw Errors::invalidBody(),
            };
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<array{path: list<string|int>, message: string}> empty for an input the command can take
     */
    public function issues(array $schema): array
    {
        if ($this->refused !== null) {
            return [['path' => ['data'], 'message' => $this->refused]];
        }
        $nul = [];
        foreach (Json::isObject($this->value) ? (array) $this->value : [] as $name => $value) {
            if (str_contains((string) $name, "\0") || self::holdsNul($value)) {
                $nul[] = ['path' => ['data', (string) $name], 'message' => 'holds a NUL character'];
            }
        }

        return $nul !== [] ? $nul : EventSchema::issues($this->value, $schema, ['data']);
    }

    /**
     * @param array<string, mixed> $schema
     * @param Door $door what is asked of a sender from outside; a reaction passes on what is stored
     * @return array<string, mixed> the fields, the defaults of the schema filled in
     * @throws InvalidInput for an input the command cannot take
     */
    public function fields(array $schema = [], Door $door = new Door()): array
    {
        if (($issues = $this->issues($schema)) !== []) {
            throw Errors::invalidInput($issues);
        }
        $fields = $this->outside ? $door->judged((array) $this->value) : (array) $this->value;
        foreach ($schema['properties'] ?? [] as $name => $property) {
            if (!array_key_exists($name, $fields) && array_key_exists('default', $property)) {
                $fields[$name] = $property['default'];
            }
        }

        return $fields;
    }

    private static function holdsNul(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, "\0");
        }
        foreach (is_array($value) || $value instanceof \stdClass ? (array) $value : [] as $key => $inner) {
            if (str_contains((string) $key, "\0") || self::holdsNul($inner)) {
                return true;
            }
        }

        return false;
    }
}
