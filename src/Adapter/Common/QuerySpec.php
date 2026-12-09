<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Model\BoundedContext;
use Esdm\Generator\Model\Query;
use Esdm\Generator\Model\ReadModel;
use Esdm\Generator\Rules\Queries;
use Esdm\Generator\Support\Str;

/**
 * Compiles one query of proposals 0008 (parameters, FEEL constraints, sort, pages) and 0009
 * (search fields, facets, distance) into the spec and the store filters the emitted
 * `QueryEngine` runs.
 */
final class QuerySpec
{
    /** The PHP source of the `<Query>Query` class the controller hands to the engine. */
    public static function classSource(string $namespace, string $class, Query $query, ReadModel $readModel): string
    {
        $built = Queries::plan($query, $readModel);
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $namespace . ';',
            '',
            ...array_map(static fn (string $class): string => 'use ' . substr($namespace, 0, (int) strrpos($namespace, '\\', -7)) . '\\Shared\\' . $class . ';', self::used($built['constraints'])),
            '',
            '/** Query `' . $query->name . '` (proposals 0008, 0009): its parameters, order and constraints. */',
            'final class ' . $class,
            '{',
            '    public const SPEC = ' . self::literal($built['spec'], 1) . ';',
            '',
            '    /** @return list<array{name: string, params: list<string>, fields: list<string>, filter: \Closure}> the rows each one lets in, as a filter of the store */',
            '    public static function constraints(): array',
            '    {',
            '        return [',
        ];
        foreach ($built['constraints'] as $c) {
            $lines[] = '            [';
            $lines[] = '                \'name\' => ' . var_export($c['name'], true) . ',';
            $lines[] = '                \'params\' => ' . self::literal($c['params'], 0) . ',';
            $lines[] = '                \'fields\' => ' . self::literal($c['fields'], 0) . ',';
            $lines[] = '                \'filter\' => static fn (array $p): array => ' . $c['filter'] . ',';
            $lines[] = '            ],';
        }
        $lines[] = '        ];';
        $lines[] = '    }';
        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param list<array<string, mixed>> $constraints
     * @return list<string>
     */
    private static function used(array $constraints): array
    {
        $code = implode(' ', array_column($constraints, 'filter'));

        return array_values(array_filter(['Feel\\Feel', 'Query\\QueryEngine'], static fn (string $c): bool => str_contains($code, substr((string) strrchr($c, '\\'), 1) . '::')));
    }

    /**
     * The controller action of a 0008 query: the raw query string goes to the engine, a misfit is 400.
     *
     * @return list<string>
     */
    public static function controllerAction(string $namespace, string $context, Query $query): array
    {
        $engine = '\\' . $namespace . '\\Shared\\Query\\';
        $class = '\\' . $namespace . '\\' . Str::studly($context) . '\\Query\\' . Str::studly($query->name) . 'Query';

        // a parameter refusal is thrown inside the routed query: a failed route (blueprint R3-6)
        return [
            '    #[Route(' . var_export('/' . $context . '/' . $query->name, true) . ', name: ' . var_export($context . '_' . Str::snake($query->name), true) . ', methods: [\'GET\'])]',
            '    public function ' . Str::controllerAction($query->name) . '(Request $request): JsonResponse',
            '    {',
            '        return new JsonResponse(Telemetry::route(Telemetry::QUERY_ROUTER, ' . var_export($query->domain . '.' . $context . '.' . $query->name, true) . ', Telemetry::correlationId($request), fn (): array => ' . $engine . 'QueryEngine::run(',
            '            ' . $class . '::SPEC,',
            '            ' . $class . '::constraints(),',
            '            $this->database->selectCollection(' . var_export('rm_' . Str::snake($query->readModel), true) . '),',
            '            ' . $engine . 'QueryString::parse((string) $request->server->get(\'QUERY_STRING\', \'\')),',
            '        )));',
            '    }',
        ];
    }

    /** @return list<Query> the queries a read model answers */
    public static function queriesOf(BoundedContext $context, ReadModel $readModel): array
    {
        return array_values(array_filter($context->queries, static fn (Query $q): bool => $q->readModel === $readModel->name));
    }

    /** @return list<string> the columns a list of the read model orders by as text */
    public static function sortCopyColumns(BoundedContext $context, ReadModel $readModel): array
    {
        $columns = [];
        foreach (self::queriesOf($context, $readModel) as $query) {
            foreach (Queries::plan($query, $readModel)['spec']['sorts'] as $keys) {
                foreach ($keys as $k) {
                    if ($k['kind'] === 'text') {
                        $columns[$k['field']] = true;
                    }
                }
            }
        }

        return array_map('strval', array_keys($columns));
    }

    /**
     * The indexes of a read model: its key, what its constraints compare, one per order of a list (so that a page is
     * read off the index), and the words of a search.
     *
     * @return list<array<string, int>> the first one is unique
     */
    public static function indexes(BoundedContext $context, ReadModel $readModel): array
    {
        $key = Str::camel($readModel->key());
        $compared = [];
        $orders = [];
        foreach (self::queriesOf($context, $readModel) as $query) {
            $built = Queries::plan($query, $readModel);
            foreach ($built['constraints'] as $constraint) {
                foreach ($constraint['compared'] as $field => $equality) {
                    // a search narrows by its words first, so only an equality is worth an index beside them
                    if ($equality || $readModel->paradigm !== 'search-index') {
                        $compared[$field] = [$field => 1];
                    }
                }
            }
            foreach ($built['spec']['sorts'] as $keys) {
                $order = [];
                foreach ($keys as $k) {
                    if ($k['field'] !== '') {
                        $order += ($k['kind'] === 'text' ? ['_sort.' . $k['field'] => $k['desc'] ? -1 : 1] : []) + [$k['field'] => $k['desc'] ? -1 : 1];
                    }
                }
                if ($order !== []) {
                    $orders[] = $order + [$key => 1];
                }
            }
        }
        unset($compared[$key]);
        $indexes = [[$key => 1], ...array_values($compared)];
        foreach ($orders as $order) {
            // an index is read from both ends
            if (!in_array($order, $indexes, true) && !in_array(array_map(static fn (int $d): int => -$d, $order), $indexes, true)) {
                $indexes[] = $order;
            }
        }
        $search = self::indexedSearch($context, $readModel);
        foreach ($search['fields'] ?? [] as $field) {
            $indexes[] = ['_words.' . $field['field'] => 1];
            if ($search['second']) {
                $indexes[] = ['_second.' . $field['field'] => 1];
            }
        }

        return $indexes;
    }

    /**
     * The search settings a store keeps words for (0009), or null when no query searches the read model.
     *
     * @return array<string, mixed>|null
     */
    public static function indexedSearch(BoundedContext $context, ReadModel $readModel): ?array
    {
        foreach (self::queriesOf($context, $readModel) as $query) {
            $search = Queries::plan($query, $readModel)['spec']['search'];
            if ($search !== null) {
                return $search;
            }
        }

        return null;
    }

    /** Adds the query classes and the engine for every 0008 query of a context. */
    public static function emit(\Esdm\Generator\Adapter\GeneratedProject $project, string $namespace, BoundedContext $context): bool
    {
        $any = false;
        foreach ($context->queries as $query) {
            $readModel = $context->readModel($query->readModel);
            if ($readModel === null) {
                continue;
            }
            $ctx = Str::studly($context->name);
            $class = Str::studly($query->name) . 'Query';
            $project->add('src/' . $ctx . '/Query/' . $class . '.php', self::classSource($namespace . '\\' . $ctx . '\\Query', $class, $query, $readModel));
            $any = true;
        }

        return $any;
    }

    /**
     * The catalog entry of a query: its parameters with their limits, and the search settings (1003 section 2).
     *
     * @return array<string, mixed>
     */
    public static function catalogEntry(Query $query, ReadModel $readModel): array
    {
        $spec = Queries::plan($query, $readModel)['spec'];
        $list = $spec['kind'] === 'list';
        $params = [];
        // what every list query takes, declared or not (0008 section 5)
        $paging = $list ? ['page' => ['type' => 'integer', 'default' => 1], 'pageSize' => ['type' => 'integer', 'default' => 50, 'maximum' => 200]] : [];
        foreach ($spec['params'] + $paging as $name => $schema) {
            $params[] = [
                'name' => (string) $name,
                'type' => $schema['type'],
                'required' => $schema['required'] ?? false,
                'default' => $schema['default'] ?? null,
                'maximum' => $schema['maximum'] ?? null,
                'enum' => $schema['enum'] ?? null,
            ];
        }
        $entry = ['kind' => $list ? 'list' : 'get', 'params' => $params, 'readModel' => $query->readModel];
        $search = $spec['search'];
        if ($search !== null && $list) {
            $entry['search'] = [
                'fields' => array_map(static fn (array $f): array => ['name' => $f['field'], 'weight' => $f['weight']], $search['fields']),
                'settings' => [
                    'search-prefix' => $search['prefix'],
                    'search-typos' => $search['typos'],
                    'search-second-spelling' => $search['second'],
                    'search-synonyms' => array_map(static fn (string|int $word): array => [(string) $word, $search['synonyms'][$word]], array_keys($search['synonyms'])),
                    'search-stemming' => $search['stemming'] ? 'light' : 'off',
                    'search-prefixes' => $search['branches'],
                ],
                'facets' => $spec['facets'],
                'near' => $spec['geo'] !== null,
            ];
        }

        return $entry;
    }

    /** Whether a query lists the read model without being told anything. */
    public static function listsAll(Query $query, ReadModel $readModel): bool
    {
        $spec = Queries::plan($query, $readModel)['spec'];

        return $spec['kind'] === 'list' && array_filter($spec['params'], static fn (array $p): bool => ($p['required'] ?? false) && ($p['default'] ?? null) === null) === [];
    }

    /** A PHP literal on as few lines as stay readable: nested arrays indent by four spaces. */
    public static function literal(mixed $value, int $depth): string
    {
        if ($value === null) {
            return 'null';
        }
        if (!is_array($value)) {
            return var_export($value, true);
        }
        if ($value === []) {
            return '[]';
        }
        $isList = array_is_list($value);
        $scalarOnly = array_reduce($value, static fn (bool $c, mixed $v): bool => $c && !is_array($v), true);
        $parts = [];
        foreach ($value as $k => $v) {
            $parts[] = ($isList ? '' : var_export($k, true) . ' => ') . self::literal($v, $depth + 1);
        }
        if ($scalarOnly && strlen(implode(', ', $parts)) < 80) {
            return '[' . implode(', ', $parts) . ']';
        }
        $pad = str_repeat('    ', $depth + 1);

        return "[\n" . $pad . implode(",\n" . $pad, $parts) . ",\n" . str_repeat('    ', $depth) . ']';
    }
}
