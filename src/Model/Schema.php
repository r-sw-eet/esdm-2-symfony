<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/**
 * A parsed JSON-Schema `object` ({type, properties, required}). ESDM uses these
 * for aggregate state, command/event data and read-model rows.
 *
 * @implements \IteratorAggregate<int, Field>
 */
final class Schema implements \IteratorAggregate
{
    /**
     * @param list<Field> $fields
     * @param array<string, mixed> $raw the JSON Schema as written
     */
    public function __construct(public readonly array $fields, public readonly array $raw = [])
    {
    }

    /** @param array<string, mixed> $raw a JSON-schema object node */
    public static function fromArray(array $raw): self
    {
        $properties = (array) ($raw['properties'] ?? []);
        $required = (array) ($raw['required'] ?? []);
        $fields = [];

        foreach ($properties as $name => $definition) {
            $fields[] = self::buildField((string) $name, $definition, in_array((string) $name, $required, true));
        }

        return new self($fields, $raw);
    }

    /** Keeps an object's own properties and an array's element, which FEEL needs to bind against. */
    private static function buildField(string $name, mixed $definition, bool $required): Field
    {
        $definition = is_array($definition) ? $definition : [];
        $type = is_string($definition['type'] ?? null) ? $definition['type'] : 'mixed';
        $nested = [];
        $element = null;

        if ($type === 'object') {
            $innerRequired = (array) ($definition['required'] ?? []);
            foreach ((array) ($definition['properties'] ?? []) as $innerName => $innerDefinition) {
                $nested[] = self::buildField(
                    (string) $innerName,
                    $innerDefinition,
                    in_array((string) $innerName, $innerRequired, true),
                );
            }
        }
        if ($type === 'array' && isset($definition['items'])) {
            $element = self::buildField('item', $definition['items'], true);
        }

        return new Field(
            name: $name,
            jsonType: $type,
            required: $required,
            default: $definition['default'] ?? null,
            hasDefault: array_key_exists('default', $definition),
            isIdentity: false,
            nested: $nested,
            element: $element,
            schema: $definition,
        );
    }

    public function field(string $name): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    public function has(string $name): bool
    {
        return $this->field($name) !== null;
    }

    public function getIterator(): \Iterator
    {
        return new \ArrayIterator($this->fields);
    }
}
