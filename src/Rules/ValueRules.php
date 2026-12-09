<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use App\Shared\Values\Values;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Findings;

/** The value words of a command's JSON Schema: what is checked when the command comes from outside, and what is not. */
final class ValueRules
{
    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'];

    /** Words that narrow a value and that no generator checks. */
    private const UNCHECKED = [
        'pattern', 'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', '$ref', '$dynamicRef', 'contains', 'minContains', 'maxContains',
        'prefixItems', 'additionalItems', 'unevaluatedItems', 'additionalProperties', 'unevaluatedProperties', 'patternProperties',
        'propertyNames', 'minProperties', 'maxProperties', 'dependencies', 'dependentRequired', 'dependentSchemas',
    ];

    /** @return array<string, array<string, mixed>> what a command from outside is judged by, per field */
    public static function of(Aggregate $aggregate, Command $command, Findings $findings = new Findings()): array
    {
        $found = new Findings();
        $rules = [];
        foreach (array_diff_key($command->data->raw, ['type' => 1, 'properties' => 1, 'required' => 1]) as $word => $value) {
            if (self::isWord((string) $word) || (in_array($word, self::UNCHECKED, true) && !self::admitsAll($value))) {
                $found->warning(sprintf('its data has "%s", which is not checked', $word));
            }
        }
        foreach ($command->data as $field) {
            if (self::isIdentity($aggregate, $field)) {
                // the identity is judged by its own rule (1002), so the words of its schema are not asked
                foreach (array_keys($field->schema) as $word) {
                    if ($word !== 'type' && (self::isWord((string) $word) || in_array($word, self::UNCHECKED, true))) {
                        $found->warning(sprintf('the identity "%s" has "%s", which is not checked', $field->name, $word));
                    }
                }
                continue;
            }
            $errors = count($found->errors);
            $rule = self::ruleOf($command->data->raw['properties'][$field->name] ?? [], sprintf('"%s"', $field->name), $found);
            if (self::asksMore($rule)) {
                $rules[$field->name] = $rule;
            }
            if (!$field->hasDefault || count($found->errors) > $errors) {
                continue;
            }
            $issues = [];
            Values::judge($rule, $field->default, [$field->name], $issues);
            if ($issues !== []) {
                $found->error(sprintf('the default %s of "%s" %s', self::json($field->default), $field->name, $issues[0]['message']));
            }
        }
        foreach ($found->errors as $error) {
            $findings->error(sprintf('core: command "%s": %s', $command->name, $error));
        }
        foreach ($found->warnings as $warning) {
            $findings->warning(sprintf('core: command "%s": %s', $command->name, $warning));
        }

        return $rules;
    }

    /** @return list<string> the fields of a command that take any value, whose content the stores must keep (R9-12) */
    public static function open(Aggregate $aggregate, Command $command): array
    {
        return array_values(array_map(static fn (Field $f): string => $f->name, array_filter(
            $command->data->fields,
            static fn (Field $f): bool => self::isOpen($f) && !self::isIdentity($aggregate, $f),
        )));
    }

    private static function isOpen(Field $field): bool
    {
        return match ($field->jsonType) {
            'string', 'boolean', 'integer', 'number' => false,
            'array' => $field->element === null || self::isOpen($field->element),
            default => true,
        };
    }

    private static function isIdentity(Aggregate $aggregate, Field $field): bool
    {
        return !$aggregate->free && $field->name === $aggregate->identityField;
    }

    /** Whether the word has a value it can have; null for a word that is not checked. */
    private static function fits(string $word, mixed $value): ?bool
    {
        $isNumber = (is_int($value) || is_float($value)) && is_finite((float) $value);

        return match ($word) {
            'type' => (is_string($value) || (is_array($value) && array_is_list($value) && $value !== [])) && array_diff(array_filter((array) $value, is_string(...)), self::TYPES) === [] && array_filter((array) $value, is_string(...)) === (array) $value,
            'enum' => is_array($value) && array_is_list($value) && $value !== [],
            'const', 'items' => true,
            'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum' => $isNumber,
            'multipleOf' => $isNumber && $value > 0,
            'minLength', 'maxLength', 'minItems', 'maxItems' => is_int($value) && $value >= 0,
            'format' => is_string($value),
            'uniqueItems' => is_bool($value),
            'required' => is_array($value) && array_is_list($value) && array_filter($value, is_string(...)) === $value,
            'properties' => self::isObject($value),
            default => null,
        };
    }

    private static function isWord(string $word): bool
    {
        return self::fits($word, null) !== null;
    }

    private static function isObject(mixed $value): bool
    {
        return $value instanceof \stdClass || (is_array($value) && !array_is_list($value));
    }

    private static function admitsAll(mixed $schema): bool
    {
        return $schema === true || $schema === [] || (self::isObject($schema) && (array) $schema === []);
    }

    /**
     * The rule of a schema, with a finding per word that is not checked or has a value it cannot have.
     *
     * @return array<string, mixed>
     */
    private static function ruleOf(mixed $schema, string $at, Findings $found): array
    {
        if ($schema === null || self::admitsAll($schema)) {
            return [];
        }
        if (!self::isObject($schema)) {
            $found->error(sprintf('%s has the schema %s, which is none a value can have', $at, self::json($schema)));

            return [];
        }
        $out = [];
        foreach ((array) $schema as $word => $value) {
            $word = (string) $word;
            $fits = self::fits($word, $value);
            if (in_array($word, self::UNCHECKED, true) && !self::admitsAll($value)) {
                $found->warning(sprintf('%s has "%s", which is not checked', $at, $word));
            } elseif ($word === 'format' && !in_array($value, ['date', 'date-time'], true)) {
                $found->warning(sprintf('%s has the format "%s", which is not checked', $at, is_string($value) ? $value : self::json($value)));
            } elseif ($fits === false) {
                $found->error(sprintf('%s has "%s" with the value %s', $at, $word, self::json($value)));
            } elseif ($word === 'items') {
                $out[$word] = self::ruleOf($value, 'an item of ' . $at, $found);
            } elseif ($word === 'properties') {
                foreach ((array) $value as $name => $inner) {
                    $out[$word][$name] = self::ruleOf($inner, sprintf('"%s" of %s', $name, $at), $found);
                }
            } elseif ($fits === true) {
                $out[$word] = $value;
            }
        }

        return $out;
    }

    /**
     * Whether the rule asks for more than the types the input schema checks by itself.
     *
     * @param array<string, mixed> $rule
     */
    private static function asksMore(array $rule): bool
    {
        $type = $rule['type'] ?? null;
        $properties = $rule['properties'] ?? [];

        return array_diff_key($rule, ['type' => 1, 'items' => 1, 'properties' => 1, 'required' => 1]) !== []
            || is_array($type)
            || (isset($rule['items']) && ($type !== 'array' || self::asksMore($rule['items'])))
            || ((isset($rule['properties']) || isset($rule['required'])) && $type !== 'object')
            || array_diff($rule['required'] ?? [], array_map(strval(...), array_keys($properties))) !== []
            || array_filter($properties, self::asksMore(...)) !== [];
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
