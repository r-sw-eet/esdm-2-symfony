<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Query;
use Esdm\Generator\Model\ReadModel;
use Esdm\Generator\Support\Str;

/** The search annotations of a read model (proposal 0009): their rules and what the engine reads of them. */
final class Search
{
    private const PREFIX = 'esdm-extensions.io/';
    private const SETTINGS = ['search-prefix', 'search-typos', 'search-second-spelling', 'search-synonyms', 'search-stemming', 'search-prefixes'];

    /** These rules need no query, so a read model nothing reads is judged as well. */
    public static function check(ReadModel $readModel, Findings $findings): void
    {
        $fields = self::annotation($readModel, 'search-fields');
        if ($readModel->paradigm !== 'search-index' && ($fields !== null || self::annotation($readModel, 'geo-point') !== null)) {
            $findings->error(self::at($readModel, 'E1', 'search-fields or geo-point without the paradigm search-index'));

            return;
        }
        if ($readModel->paradigm === 'search-index' && $fields === null) {
            $findings->warning(self::at($readModel, 'W1', 'search-index without search-fields'));
        }
        foreach ($fields !== null ? [] : self::SETTINGS as $setting) {
            if (self::annotation($readModel, $setting) !== null) {
                $findings->error(self::at($readModel, 'E9', '"%s" without search-fields', $setting));
            }
        }
        self::settings($readModel, $findings);
        self::geo($readModel, $findings);
    }

    /** @return ?array<string, mixed> null when the read model has no search fields */
    public static function settings(ReadModel $readModel, Findings $findings = new Findings()): ?array
    {
        $annotation = self::annotation($readModel, 'search-fields');
        if ($annotation === null || $readModel->paradigm !== 'search-index') {
            return null;
        }
        $fail = static fn (string $message, string ...$names) => $findings->error(self::at($readModel, 'E9', $message, ...$names));
        $fields = self::fields($readModel, $annotation, $findings);
        $prefix = self::annotation($readModel, 'search-prefix') ?? '3';
        if ($prefix !== 'off' && preg_match('/^[1-9]\d*$/D', $prefix) !== 1) {
            $fail('search-prefix "%s" is not a whole number or off', $prefix);
        }
        $typos = self::annotation($readModel, 'search-typos') ?? '5, 9';
        $lengths = preg_match('/^(\d+)\s*,\s*(\d+)$/D', $typos, $m) === 1 ? [(int) $m[1], (int) $m[2]] : [0, 0];
        if ($typos !== 'off' && ($lengths[0] < 1 || $lengths[0] > $lengths[1])) {
            $fail('search-typos "%s" is not "a, b" with 1 <= a <= b, or off', $typos);
        }
        $second = self::annotation($readModel, 'search-second-spelling') ?? 'on';
        if (!in_array($second, ['on', 'off'], true)) {
            $fail('search-second-spelling "%s" is not on or off', $second);
        }
        $stemming = self::annotation($readModel, 'search-stemming') ?? 'off';
        if (!in_array($stemming, ['off', 'light'], true)) {
            $fail('search-stemming "%s" is not off or light', $stemming);
        }
        $spec = [
            'fields' => $fields,
            'prefix' => $prefix === 'off' ? null : (int) $prefix,
            'typos' => $typos === 'off' ? null : $lengths,
        ];

        return $fields === [] ? null : $spec + [
            'memo' => json_encode([$spec['prefix'], $spec['typos']], JSON_THROW_ON_ERROR),
            'second' => $second === 'on',
            'stemming' => $stemming === 'light',
            'synonyms' => self::synonyms($readModel, $fail),
            'branches' => self::branches($readModel, $fail),
        ];
    }

    /** @return ?array{string, string} the fields of the latitude and the longitude */
    public static function geo(ReadModel $readModel, Findings $findings = new Findings()): ?array
    {
        $annotation = self::annotation($readModel, 'geo-point');
        if ($annotation === null || $readModel->paradigm !== 'search-index') {
            return null;
        }
        $names = array_map(trim(...), explode(',', $annotation));
        foreach ($names as $name) {
            $column = $readModel->columns->field($name);
            if ($column === null || $column->jsonType !== 'number' || !$column->required) {
                $findings->error(self::at($readModel, 'E7', 'geo-point field "%s" is not a required number', $name));
            }
        }
        if (count($names) !== 2) {
            $findings->error(self::at($readModel, 'E7', 'geo-point names %s fields, not two', (string) count($names)));
        }

        return [Str::camel($names[0]), Str::camel($names[1] ?? '')];
    }

    /**
     * @param ?array<string, mixed> $index
     * @return list<string>
     */
    public static function facets(Query $query, ReadModel $readModel, ?array $index, \Closure $fail): array
    {
        $annotation = $query->annotation(self::PREFIX . 'facets');
        if ($annotation === null) {
            return [];
        }
        if ($index === null) {
            $fail('0009 E4', 'facets "%s" on "%s", which is no search index', $annotation, $readModel->name);

            return [];
        }
        if (!$query->listResult) {
            $fail('0009 E8', 'a one-row query carries facets');
        }
        $names = self::list($annotation);
        foreach ($names as $name) {
            if (!self::isText($readModel->columns->field($name))) {
                $fail('0009 E4', 'facet "%s" is not a string or string array', $name);
            }
        }

        return array_map(Str::camel(...), $names);
    }

    /** @return list<array{field: string, weight: float}> */
    private static function fields(ReadModel $readModel, string $annotation, Findings $findings): array
    {
        $fields = [];
        foreach (self::list($annotation) as $part) {
            [$name, $weight] = explode('^', $part, 2) + [1 => '1'];
            if (!self::isText($readModel->columns->field($name))) {
                $findings->error(self::at($readModel, 'E2', 'search field "%s" is not a string or string array of "%s"', $name, $readModel->name));
            } elseif (!is_numeric($weight) || (float) $weight <= 0 || fmod((float) $weight * 2, 1.0) !== 0.0) {
                $findings->error(self::at($readModel, 'E2', 'weight of "%s" is not a positive multiple of 0.5', $name));
            } else {
                $fields[] = ['field' => Str::camel($name), 'weight' => (float) $weight];
            }
        }

        return $fields;
    }

    /**
     * The entries as declared; the query engine applies them both ways.
     *
     * @return array<string, list<string>>
     */
    private static function synonyms(ReadModel $readModel, \Closure $fail): array
    {
        $out = [];
        foreach (preg_split('/\R/', self::annotation($readModel, 'search-synonyms') ?? '') ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$left, $right] = explode('=', $line, 2) + [1 => ''];
            $words = array_map(trim(...), [$left, ...explode(',', $right)]);
            if (array_filter($words, static fn (string $word): bool => preg_match('/^[\p{L}\p{Nd}]+$/Du', $word) !== 1) !== []) {
                $fail('search-synonyms entry "%s" is not "a = b, c" of words', $line);
                continue;
            }
            // folded like every other word; the runtime stems it when the read model stems
            $words = array_map(static fn (string $word): string => strtr(mb_strtolower($word, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']), $words);
            foreach (array_slice($words, 1) as $other) {
                $out[$words[0]][] = $other;
            }
        }

        return array_map(static fn (array $l): array => array_values(array_unique($l)), $out);
    }

    /** @return ?list<string> the fields whose words prefix cutting looks at */
    private static function branches(ReadModel $readModel, \Closure $fail): ?array
    {
        $value = self::annotation($readModel, 'search-prefixes') ?? '';
        if ($value === '') {
            return null;
        }
        if (preg_match('/^branches(?:\s*:\s*(.+))?$/D', $value, $m) !== 1) {
            $fail('search-prefixes "%s" is not "branches" or "branches: <fields>"', $value);

            return null;
        }
        $names = array_values(array_filter(self::list($m[1] ?? 'branchTitles'), $readModel->columns->has(...)));
        if ($names === []) {
            $fail('search-prefixes names no field of "%s"', $readModel->name);
        }

        return array_map(Str::camel(...), $names);
    }

    private static function annotation(ReadModel $readModel, string $name): ?string
    {
        $value = $readModel->annotation(self::PREFIX . $name);

        return $value === null ? null : trim($value);
    }

    private static function at(ReadModel $readModel, string $code, string $message, string ...$names): string
    {
        return sprintf('0009 %s: read model "%s": %s', $code, $readModel->name, sprintf($message, ...$names));
    }

    private static function isText(?Field $field): bool
    {
        return $field !== null && ($field->jsonType === 'string' || ($field->isCollection() && $field->element?->jsonType === 'string'));
    }

    /** @return list<string> */
    private static function list(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $text)), static fn (string $part): bool => $part !== ''));
    }
}
