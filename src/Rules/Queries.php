<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use App\Shared\Values\Values;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Selector;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Query;
use Esdm\Generator\Model\ReadModel;
use Esdm\Generator\Model\Schema;
use Esdm\Generator\Support\Str;

/**
 * The rules of proposals 0008 (parameters, constraints, orders) and 0009 (search, facets, distance), and what a query
 * is once they hold.
 *
 * @phpstan-type Plan array{spec: array<string, mixed>, constraints: list<array{name: string, filter: string, params: list<string>, fields: list<string>, compared: array<string, bool>}>}
 */
final class Queries
{
    private const PAGES = ['page' => 'integer', 'pageSize' => 'integer', 'sort' => 'string'];
    private const SEARCHES = ['q' => '0009 E3', 'near' => '0009 E6'];

    /** The words of a schema that check nothing, and those the parser of a query string checks, by type. */
    private const ABOUT = ['type', 'description', 'title', 'default', 'examples', '$comment'];
    private const CHECKED = [
        'string' => ['enum', 'maxLength', 'format'],
        'integer' => ['enum', 'minimum', 'maximum'],
        'number' => ['enum', 'minimum', 'maximum'],
        'boolean' => [],
        'array' => ['items'],
    ];

    /** @return Plan */
    public static function plan(Query $query, ReadModel $readModel, Findings $findings = new Findings()): array
    {
        $fail = static fn (string $code, string $message, string ...$names) => $findings->error(sprintf('%s: query "%s": %s', $code, $query->name, sprintf($message, ...$names)));
        $warn = static fn (string $code, string $message, string ...$names) => $findings->warning(sprintf('%s: query "%s": %s', $code, $query->name, sprintf($message, ...$names)));
        $list = $query->listResult;
        $params = self::params($query->parameters);
        $index = Search::settings($readModel);
        $geo = Search::geo($readModel);

        if (!$list && $query->rowHasItems) {
            $warn('0008 W3', 'a one-row result has an array property "items"');
        }
        foreach ($query->parameters as $field) {
            self::parameter($field, $fail);
        }
        self::reserved($params, $list, $index, $fail);
        $constraints = self::constraints($query, $readModel, $params, $fail, $warn);

        $lookup = !$list && $constraints === [] && $params !== [];
        if ($lookup && count($params) > 1) {
            $warn('0008 W2', 'only the first parameter looks up the key');
        }
        $facets = Search::facets($query, $readModel, $index, $fail);
        if (isset($params['near']) && ($geo === null || $index === null)) {
            $fail('0009 E6', 'near without a geo-point on the read model');
        }
        foreach ($index !== null && !isset($params['q']) ? array_intersect(['search', 'query', 'text'], array_keys($params)) : [] as $name) {
            $warn('0009 W2', '"%s" probably means q', $name);
        }

        return ['spec' => [
            'query' => $query->name,
            'kind' => $list ? 'list' : 'one',
            'key' => Str::camel($readModel->key()),
            'keyLookup' => $lookup ? array_key_first($params) : null,
            'columns' => array_map(static fn (Field $f): string => Str::camel($f->name), $readModel->columns->fields),
            'params' => $params,
            'sorts' => self::sorts($readModel, $params, $index !== null ? $geo : null, $fail),
            'search' => $index,
            'facets' => $facets,
            'geo' => $geo,
        ], 'constraints' => $constraints];
    }

    /**
     * The parameters as the engine checks them; the words of a list are those of its items.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function params(Schema $parameters): array
    {
        $params = [];
        foreach ($parameters as $field) {
            $words = ($field->element ?? $field)->schema;
            $param = ['type' => $field->jsonType, 'required' => $field->required, 'hasDefault' => $field->hasDefault];
            if ($field->hasDefault) {
                $normal = static fn (mixed $value): mixed => ($words['format'] ?? null) === 'date-time' && is_string($value) ? Values::inUtc($value) ?? $value : $value;
                $param['default'] = is_array($field->default) ? array_map($normal, $field->default) : $normal($field->default);
            }
            if ($field->isCollection()) {
                $param['items'] = $field->element->jsonType ?? 'string';
            }
            $isNumber = static fn (string $word): bool => is_int($words[$word] ?? null) || is_float($words[$word] ?? null);
            $params[$field->name] = $param
                + array_intersect_key($words, array_filter(['minimum' => $isNumber('minimum'), 'maximum' => $isNumber('maximum'), 'enum' => is_array($words['enum'] ?? null), 'maxLength' => $isNumber('maxLength')]))
                + (in_array($words['format'] ?? null, ['date', 'date-time'], true) ? ['format' => $words['format']] : []);
        }

        return $params;
    }

    /** 0008 E7 and E8: no word of a parameter is left unchecked at run time, and a default fits its own schema. */
    private static function parameter(Field $field, \Closure $fail): void
    {
        $fits = self::words(sprintf('parameter "%s"', $field->name), $field->schema, self::CHECKED, $fail);
        if ($field->element !== null) {
            $fits = self::words(sprintf('an item of "%s"', $field->name), $field->element->schema, array_diff_key(self::CHECKED, ['array' => true]), $fail) && $fits;
        }
        $above = $field->name === 'pageSize' && is_int($field->default) && $field->default > ($field->schema['maximum'] ?? PHP_INT_MAX);
        if (!$fits || !$field->hasDefault || $above) {
            return;
        }
        $issues = [];
        Values::judge(array_intersect_key($field->schema, ['type' => 1, 'items' => 1, 'enum' => 1, 'minimum' => 1, 'maximum' => 1, 'maxLength' => 1, 'format' => 1]), $field->default, [], $issues);
        if ($issues !== []) {
            $fail('0008 E8', 'the default %s of "%s" breaks its own schema', (string) json_encode($field->default, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $field->name);
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, list<string>> $checked
     */
    private static function words(string $name, array $schema, array $checked, \Closure $fail): bool
    {
        $type = is_string($schema['type'] ?? null) ? $schema['type'] : (string) json_encode($schema['type'] ?? null);
        if (!isset($checked[$type])) {
            $fail('0008 E7', '%s has the type "%s", which no query string carries', $name, $type);

            return false;
        }
        $unchecked = array_diff(array_map(strval(...), array_keys($schema)), self::ABOUT, $checked[$type]);
        foreach ($unchecked as $word) {
            $fail('0008 E7', '%s has "%s", which no target checks', $name, $word);
        }
        $format = $schema['format'] ?? null;
        if ($format === null || in_array($format, ['date', 'date-time'], true)) {
            return $unchecked === [];
        }
        $fail('0008 E7', '%s has the format "%s", which no target checks', $name, is_string($format) ? $format : (string) json_encode($format));

        return false;
    }

    /**
     * @param array<string, array<string, mixed>> $params
     * @param ?array<string, mixed> $index
     */
    private static function reserved(array $params, bool $list, ?array $index, \Closure $fail): void
    {
        foreach (self::PAGES as $name => $type) {
            if (isset($params[$name]) && !$list) {
                $fail('0008 E6', 'a one-row query declares the reserved "%s"', $name);
            }
            if (isset($params[$name]) && $params[$name]['type'] !== $type) {
                $fail('0008 E6', '"%s" must be of type %s', $name, $type);
            }
        }
        $size = $params['pageSize'] ?? ['maximum' => 0];
        if (!isset($size['maximum'])) {
            $fail('0008 E4', 'pageSize is declared without maximum');
        } elseif (is_int($size['default'] ?? null) && $size['default'] > $size['maximum']) {
            $fail('0008 E4', 'the default of pageSize is above its maximum');
        }
        foreach (array_intersect_key(self::SEARCHES, $params) as $name => $code) {
            if (!$list) {
                $fail('0009 E8', 'a one-row query declares %s', $name);
            }
            if ($params[$name]['type'] !== 'string') {
                $fail($code, '%s must be a string', $name);
            }
        }
        if (isset($params['q']) && !isset($params['q']['maxLength'])) {
            $fail('0009 E3', 'q needs a maxLength');
        }
        if (isset($params['q']) && $index === null) {
            $fail('0009 E3', 'q without search fields');
        }
    }

    /**
     * @param array<string, array<string, mixed>> $params
     * @return list<array{name: string, filter: string, params: list<string>, fields: list<string>, compared: array<string, bool>}>
     */
    private static function constraints(Query $query, ReadModel $readModel, array $params, \Closure $fail, \Closure $warn): array
    {
        $rowFields = array_map(static fn (Field $f): string => $f->name, $readModel->columns->fields);
        $names = array_map(strval(...), array_keys($params));
        $out = [];
        foreach ($query->constraints as $constraint) {
            if (!$constraint->feel) {
                $warn('0008 W1', 'constraint "%s" is prose, so it is not applied', $constraint->name);
                continue;
            }
            try {
                $out[] = ['name' => $constraint->name] + Selector::compile($constraint->rule, $rowFields, $names);
            } catch (FeelException $e) {
                $fail($e->unknownName ? '0008 E2' : '0008 E1', 'constraint "%s": %s', $constraint->name, $e->getMessage());
                continue;
            }
            foreach (Feel::read($constraint->rule, ['row' => Type::objectOf($readModel->columns)] + Type::scopeOf($query->parameters), 'predicate')[1] as $error) {
                $fail('0008 E2', 'constraint "%s": %s', $constraint->name, $error);
            }
        }
        // a parameter that nothing reads hides a filter that never applies
        $read = array_merge([], ...array_column($out, 'params'));
        foreach ($out === [] ? [] : array_diff($names, $read, array_keys(self::PAGES), array_keys(self::SEARCHES)) as $name) {
            $fail('0008 E5', 'parameter "%s" is named by no constraint', $name);
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $params
     * @param ?array{string, string} $geo
     * @return array<string, list<array<string, mixed>>>
     */
    private static function sorts(ReadModel $readModel, array $params, ?array $geo, \Closure $fail): array
    {
        if (isset($params['sort']) && !isset($params['sort']['enum'])) {
            $fail('0008 E6', '"sort" has no enum, so no order is defined');
        }
        $sorts = [];
        foreach ($params['sort']['enum'] ?? [] as $value) {
            $value = is_string($value) ? $value : (string) json_encode($value);
            $keys = [];
            foreach (explode(',', $value) as $part) {
                $desc = str_starts_with($part, '-');
                $name = $desc ? substr($part, 1) : $part;
                if ($name === 'relevance' || $name === 'distance') {
                    if ($desc) {
                        $fail($name === 'relevance' ? '0009 E5' : '0009 E6', '"-%s" is not allowed', $name);
                    }
                    if ($name === 'relevance' && !isset($params['q'])) {
                        $fail('0009 E5', 'relevance without q');
                    }
                    if ($name === 'distance' && ($geo === null || !isset($params['near']))) {
                        $fail('0009 E6', 'distance needs a geo-point and near');
                    }
                    $keys[] = ['kind' => $name, 'field' => '', 'desc' => false];
                    continue;
                }
                $column = $readModel->columns->field($name);
                if ($column === null || !$column->required) {
                    $fail('0008 E3', 'sort "%s" names "%s", which is not a required field', $value, $name);
                    continue;
                }
                $kind = match ($column->jsonType) {
                    'integer', 'number', 'boolean' => 'number',
                    'string' => in_array($column->schema['format'] ?? null, ['date', 'date-time'], true) ? 'bytes' : 'text',
                    default => null,
                };
                if ($kind === null) {
                    $fail('0008 E3', 'sort "%s" names "%s", whose type %s has no order', $value, $name, $column->jsonType);
                    continue;
                }
                $keys[] = ['kind' => $kind, 'field' => Str::camel($name), 'desc' => $desc];
            }
            $sorts[$value] = $keys;
        }

        return $sorts;
    }
}
