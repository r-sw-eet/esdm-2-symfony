<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Selector;
use Esdm\Generator\Model\BoundedContext;
use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Query;
use Esdm\Generator\Model\ReadModel;
use Esdm\Generator\Support\Str;

/**
 * Compiles one query of proposals 0008 (parameters, FEEL constraints, sort, pages) and 0009
 * (search fields, facets, distance) into the spec array and constraint closures the emitted
 * `QueryEngine` runs. Shared by both PHP targets: rows are hydrated with snake_case keys on both.
 */
final class QuerySpec
{
    private const RESERVED = ['page', 'pageSize', 'sort', 'q', 'near'];
    private const SETTINGS = [
        'esdm-extensions.io/search-prefix', 'esdm-extensions.io/search-typos',
        'esdm-extensions.io/search-second-spelling', 'esdm-extensions.io/search-synonyms',
        'esdm-extensions.io/search-stemming', 'esdm-extensions.io/search-prefixes',
    ];

    /**
     * @return array{spec: array<string, mixed>, constraints: list<array{name: string, php: string, params: list<string>, fields: list<string>}>}
     * @throws QuerySpecException when the query breaks a validation rule of 0008 or 0009
     */
    public static function build(Query $query, ReadModel $readModel): array
    {
        $list = $query->listResult;
        $column = static fn (string $field): string => Str::snake($field);
        $rowFields = array_map(static fn (Field $f): string => $f->name, $readModel->columns->fields);
        $key = self::keyColumn($readModel);

        $params = [];
        $rawProps = (array) ($query->rawParameters['properties'] ?? []);
        $required = array_map('strval', (array) ($query->rawParameters['required'] ?? []));
        foreach ($query->parameters as $field) {
            $params[$field->name] = self::paramSchema($field, (array) ($rawProps[$field->name] ?? []), in_array($field->name, $required, true));
        }
        self::checkReserved($query, $params, $list);

        $constraints = [];
        // without the annotation the constraints are prose, so none is applied (0008 W1)
        foreach ($query->usesQueryParameters() ? $query->constraints : [] as $constraint) {
            try {
                $compiled = Selector::compile($constraint['rule'], $rowFields, array_keys($params), $column);
            } catch (FeelException $e) {
                throw new QuerySpecException(sprintf('%s: constraint %s: %s', $query->name, $constraint['name'], $e->getMessage()), 'E1');
            }
            $constraints[] = ['name' => $constraint['name']] + $compiled + ['filter' => self::filter(Feel::parse($constraint['rule']), $readModel, $params)];
        }
        // E5: a declared parameter that nothing reads hides a filter that never applies
        if ($constraints !== []) {
            $read = array_merge(...array_map(static fn (array $c): array => $c['params'], $constraints));
            foreach (array_keys($params) as $name) {
                if (!in_array($name, self::RESERVED, true) && !in_array($name, $read, true)) {
                    throw new QuerySpecException(sprintf('%s: the parameter %s is named by no constraint', $query->name, $name), 'E5');
                }
            }
        }

        $search = self::search($query, $readModel, $params);
        $geo = self::geo($readModel);
        if (isset($params['near']) && $geo === null) {
            throw new QuerySpecException(sprintf('%s: near needs a geo-point on %s', $query->name, $readModel->name), 'E6');
        }

        $keyLookup = !$list && $constraints === [] && count($params) === 1 ? array_key_first($params) : null;
        $spec = [
            'query' => $query->name,
            'kind' => $list ? 'list' : 'one',
            'key' => $key,
            'keyLookup' => $keyLookup,
            'lookup' => $list ? null : self::lookup($query, $readModel, $params, $keyLookup, $key),
            'params' => $params,
            'sorts' => $list ? self::sorts($query, $readModel, $params, $search, $geo) : [],
            'storeSorts' => $list ? self::storeSorts(self::sorts($query, $readModel, $params, $search, $geo), $readModel, $key) : [],
            'search' => $search,
            'facets' => self::facets($query, $readModel, $list),
            'geo' => $geo,
        ];
        if ($list && $search !== null) {
            $spec['slim'] = self::slimColumns($spec, $constraints, $column);
        }

        return ['spec' => $spec, 'constraints' => $constraints];
    }

    /**
     * The row keys a search reads from its candidates: the key, what the constraints, facets and
     * sorts read, and the position. The page's rows are read whole afterwards.
     *
     * @param array<string, mixed> $spec
     * @param list<array<string, mixed>> $constraints
     * @param \Closure(string): string $column
     * @return list<string>
     */
    private static function slimColumns(array $spec, array $constraints, \Closure $column): array
    {
        $out = [(string) $spec['key']];
        foreach ($constraints as $constraint) {
            foreach ($constraint['fields'] as $field) {
                $out[] = $column((string) $field);
            }
        }
        array_push($out, ...array_values($spec['facets']));
        foreach ($spec['sorts'] as $keys) {
            foreach ($keys as $k) {
                if (isset($k['column'])) {
                    $out[] = (string) $k['column'];
                }
            }
        }
        if ($spec['geo'] !== null) {
            array_push($out, $spec['geo']['lat'], $spec['geo']['lng']);
        }

        return array_values(array_unique($out));
    }

    /** The PHP source of the `<Query>Query` class the controller hands to the engine. */
    public static function classSource(string $namespace, string $class, Query $query, ReadModel $readModel): string
    {
        $built = self::build($query, $readModel);
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $namespace . ';',
            '',
            '/** Query `' . $query->name . '` (proposals 0008, 0009): its parameters, order and constraints. */',
            'final class ' . $class,
            '{',
            '    public const SPEC = ' . self::literal($built['spec'], 1) . ';',
            '',
            '    /** @return list<array{name: string, params: list<string>, fields: list<string>, test: \Closure, filter: array<string, string|bool>|null}> */',
            '    public static function constraints(): array',
            '    {',
            '        return [',
        ];
        foreach ($built['constraints'] as $c) {
            $lines[] = '            [';
            $lines[] = '                \'name\' => ' . var_export($c['name'], true) . ',';
            $lines[] = '                \'params\' => ' . self::literal($c['params'], 0) . ',';
            $lines[] = '                \'fields\' => ' . self::literal($c['fields'], 0) . ',';
            $lines[] = '                \'test\' => static fn (array $row, array $p): bool => ' . $c['php'] . ',';
            $lines[] = '                \'filter\' => ' . self::literal($c['filter'], 4) . ',';
            $lines[] = '            ],';
        }
        $lines[] = '        ];';
        $lines[] = '    }';
        $lines[] = '}';
        $lines[] = '';

        $source = implode("\n", $lines);

        return str_replace('QueryEngine::', '\\' . self::engineNamespace($namespace) . '\\QueryEngine::', $source);
    }

    /**
     * The controller action of a 0008 query: the raw query string goes to the engine, a misfit is 400.
     *
     * @return list<string>
     */
    public static function controllerAction(string $namespace, string $context, Query $query, string $finderProp): array
    {
        $engine = '\\' . $namespace . '\\Shared\\Query\\';
        $class = '\\' . $namespace . '\\' . Str::studly($context) . '\\Query\\' . Str::studly($query->name) . 'Query';
        $type = $query->domain . '.' . $context . '.' . $query->name;

        // a parameter refusal is thrown inside the routed query: a failed route (blueprint R3-6)
        return [
            '    #[Route(' . var_export('/' . $context . '/' . $query->name, true) . ', name: ' . var_export($context . '_' . Str::snake($query->name), true) . ', methods: [\'GET\'])]',
            '    public function ' . Str::controllerAction($query->name) . '(Request $request): JsonResponse',
            '    {',
            '        return \\' . $namespace . '\\Shared\\Ops\\Telemetry::route(\\' . $namespace . '\\Shared\\Ops\\Telemetry::QUERY_ROUTER, ' . var_export($type, true) . ', $this->correlationId($request), function () use ($request): JsonResponse {',
            '            try {',
            '                return new JsonResponse(' . $engine . 'QueryEngine::run(',
            '                    ' . $class . '::SPEC,',
            '                    ' . $class . '::constraints(),',
            '                    $this->' . $finderProp . ',',
            '                    ' . $engine . 'QueryString::parse((string) $request->server->get(\'QUERY_STRING\', \'\')),',
            '                ));',
            '            } catch (' . $engine . 'BadQuery $e) {',
            '                return new JsonResponse($e->body(), Response::HTTP_BAD_REQUEST);',
            '            }',
            '        });',
            '    }',
        ];
    }

    /** @return list<Query> the queries a read model answers */
    public static function queriesOf(BoundedContext $context, ReadModel $readModel): array
    {
        return array_values(array_filter($context->queries, static fn (Query $q): bool => $q->readModel === $readModel->name));
    }

    /**
     * The store orders of a list's sorts, by sort value ('' when no sort is given): each key's store
     * columns in turn, then the row key. A text key orders by its stored sort copy, then by itself,
     * as the engine does; a sort by relevance or distance, or a key that is not text, has none.
     *
     * @param array<string, list<array<string, mixed>>> $sorts
     * @return array<string, list<array{column: string, desc: bool, text: bool}>>
     */
    private static function storeSorts(array $sorts, ReadModel $readModel, string $key): array
    {
        if (!self::isTextColumn($readModel, $key)) {
            return [];
        }
        $last = ['column' => $key, 'desc' => false, 'text' => true];
        $out = ['' => [$last]];
        foreach ($sorts as $value => $keys) {
            $order = [];
            foreach ($keys as $k) {
                $desc = (bool) ($k['desc'] ?? false);
                $column = (string) ($k['column'] ?? '');
                if ($k['kind'] === 'text') {
                    $order[] = ['column' => '_sort_' . $column, 'desc' => $desc, 'text' => true];
                    $order[] = ['column' => $column, 'desc' => $desc, 'text' => true];
                } elseif ($k['kind'] === 'bytes' && self::isTextColumn($readModel, $column)) {
                    $order[] = ['column' => $column, 'desc' => $desc, 'text' => true];
                } elseif ($k['kind'] === 'number') {
                    $order[] = ['column' => $column, 'desc' => $desc, 'text' => false];
                } else {
                    continue 2;
                }
            }
            $order[] = $last;
            $out[(string) $value] = $order;
        }

        return $out;
    }

    /** @return list<string> the columns a read model keeps a sort copy of, for its lists to order in the store */
    public static function sortCopyColumns(BoundedContext $context, ReadModel $readModel): array
    {
        $columns = [];
        foreach (self::storeOrders($context, $readModel) as $order) {
            foreach ($order as $entry) {
                if (str_starts_with($entry['column'], '_sort_')) {
                    $columns[substr($entry['column'], 6)] = true;
                }
            }
        }

        return array_keys($columns);
    }

    /** @return list<list<array{column: string, desc: bool, text: bool}>> every distinct store order of a read model's lists */
    public static function storeOrders(BoundedContext $context, ReadModel $readModel): array
    {
        $orders = [];
        foreach (self::queriesOf($context, $readModel) as $query) {
            foreach (self::build($query, $readModel)['spec']['storeSorts'] as $order) {
                $orders[json_encode($order, JSON_THROW_ON_ERROR)] = $order;
            }
        }

        return array_values($orders);
    }

    /**
     * The search settings a store keeps words for (0009), or null when no query searches the read model.
     *
     * @return array<string, mixed>|null
     */
    public static function indexedSearch(BoundedContext $context, ReadModel $readModel): ?array
    {
        foreach (self::queriesOf($context, $readModel) as $query) {
            $search = self::build($query, $readModel)['spec']['search'];
            if ($search !== null) {
                return $search;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $search
     * @return list<string> the row keys a row's stored words come from: search and branch fields
     */
    public static function wordColumns(array $search): array
    {
        $columns = array_map(static fn (array $f): string => $f['column'], $search['fields']);

        return array_values(array_unique([...$columns, ...array_values($search['branches'] ?? [])]));
    }

    /**
     * The store form of a constraint, when its whole rule is one the store answers by an index:
     * `row.f = p`, `list contains(p, row.f)`, `list contains(row.f, p)` or
     * `some x in row.f satisfies list contains(p, x)`. The engine still tests every row it gets.
     *
     * @param array<string, mixed> $ast
     * @param array<string, array<string, mixed>> $params
     * @return array{op: string, column: string, param: string}|null
     */
    public static function filter(array $ast, ReadModel $readModel, array $params): ?array
    {
        $field = static function (array $n) use ($readModel): ?Field {
            $isRow = ($n['t'] ?? '') === 'path' && ($n['target']['t'] ?? '') === 'id' && $n['target']['name'] === 'row';

            return $isRow ? $readModel->columns->field((string) $n['property']) : null;
        };
        $param = static fn (array $n): ?array => ($n['t'] ?? '') === 'id' && isset($params[$n['name']]) ? ['name' => (string) $n['name']] + $params[$n['name']] : null;
        $scalar = static fn (?string $type): string => in_array($type, ['integer', 'number'], true) ? 'number' : (string) $type;
        $textList = static fn (?Field $f): bool => $f !== null && $f->jsonType === 'array' && ($f->element?->jsonType ?? 'string') === 'string';
        // exact: the store admits the rows the rule admits, no more (a float's text form may round)
        $form = static fn (string $op, Field $f, array $p): array => ['op' => $op, 'column' => Str::snake($f->name), 'param' => $p['name'], 'exact' => $f->jsonType !== 'number'];

        if ($ast['t'] === 'bin' && $ast['op'] === '=') {
            foreach ([[$ast['l'], $ast['r']], [$ast['r'], $ast['l']]] as [$l, $r]) {
                $f = $field($l);
                $p = $param($r);
                if ($f !== null && $p !== null && in_array($f->jsonType, ['string', 'integer', 'number', 'boolean'], true)
                    && $scalar($f->jsonType) === $scalar($p['type'])) {
                    return $form('eq', $f, $p);
                }
            }

            return null;
        }
        if ($ast['t'] === 'call' && $ast['fn'] === 'list contains' && count($ast['args']) === 2) {
            [$list, $item] = $ast['args'];
            $p = $param($list);
            $f = $field($item);
            if ($p !== null && $f !== null && $p['type'] === 'array' && ($p['items'] ?? 'string') === 'string' && $f->jsonType === 'string') {
                return $form('in', $f, $p);
            }
            $f = $field($list);
            $p = $param($item);
            if ($p !== null && $textList($f) && $p['type'] === 'string') {
                return $form('has', $f, $p);
            }

            return null;
        }
        if ($ast['t'] === 'quant' && !$ast['every'] && $textList($field($ast['collection']))) {
            $pred = $ast['predicate'];
            $isVar = static fn (array $n): bool => ($n['t'] ?? '') === 'id' && $n['name'] === $ast['variable'];
            if ($pred['t'] === 'call' && $pred['fn'] === 'list contains' && count($pred['args']) === 2 && $isVar($pred['args'][1])) {
                $p = $param($pred['args'][0]);
                if ($p !== null && $p['type'] === 'array' && ($p['items'] ?? 'string') === 'string') {
                    return $form('hasAny', $field($ast['collection']), $p);
                }
            }
        }

        return null;
    }

    /**
     * The columns a store indexes for the queries of a read model, besides its key: every field a
     * constraint compares on a tabular read model, the fields compared with `=` on a search index,
     * and the lookup columns. A list column is true (an inverted index), a scalar one false.
     *
     * @return array<string, bool> column => holds a list
     */
    public static function indexedColumns(BoundedContext $context, ReadModel $readModel): array
    {
        $key = self::keyColumn($readModel);
        $fields = [];
        foreach (self::queriesOf($context, $readModel) as $query) {
            foreach ($query->usesQueryParameters() ? $query->constraints : [] as $constraint) {
                $ast = Feel::parse($constraint['rule']);
                $named = $readModel->paradigm === 'search-index' ? self::equalityFields($ast) : self::rowFields($ast);
                array_push($fields, ...$named);
            }
        }
        $out = [];
        foreach (self::lookupColumns($context, $readModel) as $column) {
            $out[$column] = false;
        }
        foreach ($fields as $name) {
            $f = $readModel->columns->field($name);
            $column = Str::snake($name);
            if ($f !== null && $column !== $key) {
                $out[$column] = in_array($f->jsonType, ['array', 'object'], true);
            }
        }

        return $out;
    }

    /** @return list<string> every `row.<field>` a rule (or a part of one) names */
    private static function rowFields(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        if (($node['t'] ?? '') === 'path' && ($node['target']['t'] ?? '') === 'id' && $node['target']['name'] === 'row') {
            return [(string) $node['property']];
        }
        $out = [];
        foreach ($node as $child) {
            array_push($out, ...self::rowFields($child));
        }

        return $out;
    }

    /** @return list<string> the fields a `row.<field> = ...` comparison names */
    private static function equalityFields(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        if (($node['t'] ?? '') === 'bin' && $node['op'] === '=') {
            return [...self::rowFields($node['l']), ...self::rowFields($node['r'])];
        }
        $out = [];
        foreach ($node as $child) {
            array_push($out, ...self::equalityFields($child));
        }

        return $out;
    }

    /** @return list<string> the columns one-row queries look rows up by, besides the key */
    public static function lookupColumns(BoundedContext $context, ReadModel $readModel): array
    {
        $key = self::keyColumn($readModel);
        $out = [];
        foreach (self::queriesOf($context, $readModel) as $query) {
            $column = self::build($query, $readModel)['spec']['lookup']['column'] ?? null;
            if ($column !== null && $column !== $key && !in_array($column, $out, true)) {
                $out[] = $column;
            }
        }

        return $out;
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

    /** Catalog entry params (0008 §5): type, required, default, maximum and enum per parameter. */
    /**
     * The catalog entry's extra keys for a query with parameters (0008 §5, 0009 catalog): each
     * parameter with its schema, the sort keys, the constraints, and the search settings.
     *
     * @return array<string, mixed>
     */
    public static function catalogEntry(Query $query, ReadModel $readModel): array
    {
        $spec = self::build($query, $readModel)['spec'];
        $params = [];
        foreach ($spec['params'] as $name => $schema) {
            $params[] = ['name' => $name] + array_filter($schema, static fn (mixed $v): bool => $v !== null && $v !== false);
        }
        $entry = [
            'answer' => $spec['kind'] === 'one' ? 'one-row' : 'page',
            'params' => $params,
            'sorts' => array_keys($spec['sorts']),
            'constraints' => array_map(static fn (array $c): array => ['name' => $c['name'], 'rule' => $c['rule']], $query->constraints),
        ];
        if (($spec['search'] ?? null) !== null) {
            $search = $spec['search'];
            $entry['search'] = [
                'fields' => array_map(static fn (array $f): array => ['field' => $f['field'], 'weight' => $f['weight']], $search['fields']),
                'prefix' => $search['prefix'],
                'typos' => $search['typos'],
                'secondSpelling' => $search['second'],
                'stemming' => $search['stemming'],
                'synonyms' => $search['synonyms'] !== [],
                'prefixes' => $search['branches'] !== null,
            ];
        }
        if (($spec['facets'] ?? []) !== []) {
            $entry['facets'] = array_keys($spec['facets']);
        }
        if (($spec['geo'] ?? null) !== null) {
            $entry['near'] = true;
        }

        return $entry;
    }

    private static function engineNamespace(string $queryNamespace): string
    {
        return explode('\\', $queryNamespace)[0] . '\\Shared\\Query';
    }

    /** @return array<string, mixed> */
    private static function paramSchema(Field $field, array $raw, bool $required): array
    {
        $schema = ['type' => $field->jsonType, 'required' => $required, 'hasDefault' => $field->hasDefault];
        if ($field->hasDefault) {
            $schema['default'] = $field->default;
        }
        if ($field->jsonType === 'array') {
            $schema['items'] = (string) ($raw['items']['type'] ?? 'string');
        }
        foreach (['minimum', 'maximum', 'enum', 'maxLength'] as $rule) {
            if (array_key_exists($rule, $raw)) {
                $schema[$rule] = $raw[$rule];
            }
        }

        return $schema;
    }

    /** @param array<string, array<string, mixed>> $params */
    private static function checkReserved(Query $query, array $params, bool $list): void
    {
        foreach (['page', 'pageSize', 'sort', 'q', 'near'] as $reserved) {
            if (!$list && isset($params[$reserved])) {
                throw new QuerySpecException(sprintf('%s: a one-row query takes no %s', $query->name, $reserved), $reserved === 'q' || $reserved === 'near' ? '0009-E8' : 'E6');
            }
        }
        foreach (['page' => 'integer', 'pageSize' => 'integer', 'sort' => 'string', 'q' => 'string', 'near' => 'string'] as $name => $type) {
            if (isset($params[$name]) && $params[$name]['type'] !== $type) {
                throw new QuerySpecException(sprintf('%s: %s must be a %s', $query->name, $name, $type), 'E6');
            }
        }
        if (isset($params['pageSize'])) {
            $max = $params['pageSize']['maximum'] ?? null;
            if ($max === null || (($params['pageSize']['hasDefault'] ?? false) && $params['pageSize']['default'] > $max)) {
                throw new QuerySpecException(sprintf('%s: pageSize needs a maximum at or above its default', $query->name), 'E4');
            }
        }
        if (isset($params['sort']) && !isset($params['sort']['enum'])) {
            throw new QuerySpecException(sprintf('%s: sort needs an enum of the orders a caller may ask for', $query->name), 'E6');
        }
        if (isset($params['q']) && !isset($params['q']['maxLength'])) {
            throw new QuerySpecException(sprintf('%s: q needs a maxLength', $query->name), '0009-E3');
        }
    }

    /**
     * @param array<string, array<string, mixed>> $params
     * @param array<string, mixed>|null $search
     * @param array{lat: string, lng: string}|null $geo
     * @return array<string, list<array<string, mixed>>>
     */
    private static function sorts(Query $query, ReadModel $readModel, array $params, ?array $search, ?array $geo): array
    {
        $sorts = [];
        foreach ((array) ($params['sort']['enum'] ?? []) as $value) {
            $keys = [];
            foreach (explode(',', (string) $value) as $part) {
                $part = trim($part);
                $desc = str_starts_with($part, '-');
                $name = ltrim($part, '-');
                if ($name === 'relevance' || $name === 'distance') {
                    if ($desc) {
                        throw new QuerySpecException(sprintf('%s: -%s is not allowed', $query->name, $name), $name === 'relevance' ? '0009-E5' : '0009-E6');
                    }
                    if ($name === 'relevance' && ($search === null || !isset($params['q']))) {
                        throw new QuerySpecException(sprintf('%s: relevance needs q and search fields', $query->name), '0009-E5');
                    }
                    if ($name === 'distance' && ($geo === null || !isset($params['near']))) {
                        throw new QuerySpecException(sprintf('%s: distance needs near and a geo-point', $query->name), '0009-E6');
                    }
                    $keys[] = ['kind' => $name];
                    continue;
                }
                $field = $readModel->columns->field($name);
                if ($field === null || !in_array($name, $readModel->requiredColumns, true)) {
                    throw new QuerySpecException(sprintf('%s: the sort field %s is not a required field of %s', $query->name, $name, $readModel->name), 'E3');
                }
                $format = $readModel->format($name);
                $kind = match (true) {
                    in_array($field->jsonType, ['integer', 'number', 'boolean'], true) => 'number',
                    $field->jsonType === 'string' && !in_array($format, ['date', 'date-time'], true) => 'text',
                    default => 'bytes',
                };
                $keys[] = ['kind' => $kind, 'column' => Str::snake($name), 'desc' => $desc];
            }
            $sorts[(string) $value] = $keys;
        }

        return $sorts;
    }

    /**
     * @param array<string, array<string, mixed>> $params
     * @return array<string, mixed>|null
     */
    private static function search(Query $query, ReadModel $readModel, array $params): ?array
    {
        $annotation = $readModel->annotation('esdm-extensions.io/search-fields');
        if ($annotation === null || trim($annotation) === '') {
            foreach (self::SETTINGS as $setting) {
                if ($readModel->annotation($setting) !== null) {
                    throw new QuerySpecException(sprintf('%s: %s needs search-fields', $readModel->name, $setting), '0009-E9');
                }
            }
            if (isset($params['q'])) {
                throw new QuerySpecException(sprintf('%s: q needs search fields on %s', $query->name, $readModel->name), '0009-E3');
            }

            return null;
        }
        if ($readModel->paradigm !== 'search-index') {
            throw new QuerySpecException(sprintf('%s: search-fields needs paradigm search-index', $readModel->name), '0009-E1');
        }

        $fields = [];
        foreach (array_filter(array_map('trim', explode(',', $annotation))) as $entry) {
            [$name, $weight] = array_pad(explode('^', $entry, 2), 2, '1');
            $name = trim($name);
            self::requireTextField($readModel, $name, '0009-E2', 'search field');
            $w = (float) $weight;
            if (!is_numeric(trim($weight)) || $w <= 0 || fmod($w * 2, 1.0) !== 0.0) {
                throw new QuerySpecException(sprintf('%s: the weight of %s is not a positive multiple of 0.5', $readModel->name, $name), '0009-E2');
            }
            $fields[] = ['field' => $name, 'column' => Str::snake($name), 'weight' => $w];
        }

        return [
            'fields' => $fields,
            'prefix' => self::prefixSetting($readModel),
            'typos' => self::typoSetting($readModel),
            'second' => self::onOff($readModel, 'esdm-extensions.io/search-second-spelling', 'on', ['on', 'off']) === 'on',
            'stemming' => self::onOff($readModel, 'esdm-extensions.io/search-stemming', 'off', ['off', 'light']) === 'light',
            'synonyms' => self::synonyms($readModel),
            'branches' => self::branches($readModel),
        ];
    }

    private static function prefixSetting(ReadModel $readModel): ?int
    {
        $value = trim($readModel->annotation('esdm-extensions.io/search-prefix') ?? '3');
        if ($value === 'off') {
            return null;
        }
        if (preg_match('/^[1-9]\d*$/', $value) !== 1) {
            throw new QuerySpecException(sprintf('%s: search-prefix must be a whole number from 1 or "off"', $readModel->name), '0009-E9');
        }

        return (int) $value;
    }

    /** @return array{0: int, 1: int}|null */
    private static function typoSetting(ReadModel $readModel): ?array
    {
        $value = trim($readModel->annotation('esdm-extensions.io/search-typos') ?? '5, 9');
        if ($value === 'off') {
            return null;
        }
        if (preg_match('/^(\d+)\s*,\s*(\d+)$/', $value, $m) !== 1 || (int) $m[1] < 1 || (int) $m[1] > (int) $m[2]) {
            throw new QuerySpecException(sprintf('%s: search-typos must be "a, b" with 1 <= a <= b, or "off"', $readModel->name), '0009-E9');
        }

        return [(int) $m[1], (int) $m[2]];
    }

    /** @param list<string> $allowed */
    private static function onOff(ReadModel $readModel, string $annotation, string $default, array $allowed): string
    {
        $value = trim($readModel->annotation($annotation) ?? $default);
        if (!in_array($value, $allowed, true)) {
            throw new QuerySpecException(sprintf('%s: %s must be one of %s', $readModel->name, $annotation, implode(', ', $allowed)), '0009-E9');
        }

        return $value;
    }

    /**
     * Synonyms hold both ways: `a = b, c` lets a find b and c, and b and c find a.
     *
     * @return array<string, list<string>>
     */
    private static function synonyms(ReadModel $readModel): array
    {
        $value = trim($readModel->annotation('esdm-extensions.io/search-synonyms') ?? '');
        $out = [];
        foreach (preg_split('/\R/', $value) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (substr_count($line, '=') !== 1) {
                throw new QuerySpecException(sprintf('%s: a synonym line is "a = b, c": %s', $readModel->name, $line), '0009-E9');
            }
            [$left, $right] = explode('=', $line);
            $word = self::singleWord($readModel, $left);
            foreach (array_filter(array_map('trim', explode(',', $right))) as $other) {
                $synonym = self::singleWord($readModel, $other);
                $out[$word][] = $synonym;
                $out[$synonym][] = $word;
            }
        }

        return array_map(static fn (array $l): array => array_values(array_unique($l)), $out);
    }

    /** A synonym is folded like every other word; the runtime stems it when the read model stems. */
    private static function singleWord(ReadModel $readModel, string $text): string
    {
        $folded = strtr(mb_strtolower(trim($text)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        if (preg_match('/^[\p{L}\p{Nd}]+$/u', $folded) !== 1) {
            throw new QuerySpecException(sprintf('%s: the synonym "%s" is not one word', $readModel->name, trim($text)), '0009-W3');
        }

        return $folded;
    }

    /** @return array<string, string>|null branch field => row key, for prefix cutting */
    private static function branches(ReadModel $readModel): ?array
    {
        $value = trim($readModel->annotation('esdm-extensions.io/search-prefixes') ?? '');
        if ($value === '') {
            return null;
        }
        if (preg_match('/^branches(?:\s*:\s*(.+))?$/', $value, $m) !== 1) {
            throw new QuerySpecException(sprintf('%s: search-prefixes must be "branches" or "branches: a, b"', $readModel->name), '0009-E9');
        }
        $names = isset($m[1]) ? array_filter(array_map('trim', explode(',', $m[1]))) : ['branchTitles'];
        $out = [];
        foreach ($names as $name) {
            if (!$readModel->columns->has($name)) {
                throw new QuerySpecException(sprintf('%s: search-prefixes names %s, which is not a field', $readModel->name, $name), '0009-E9');
            }
            $out[$name] = Str::snake($name);
        }

        return $out;
    }

    /** @return array{lat: string, lng: string}|null */
    private static function geo(ReadModel $readModel): ?array
    {
        $value = $readModel->annotation('esdm-extensions.io/geo-point');
        if ($value === null) {
            return null;
        }
        if ($readModel->paradigm !== 'search-index') {
            throw new QuerySpecException(sprintf('%s: geo-point needs paradigm search-index', $readModel->name), '0009-E1');
        }
        $names = array_map('trim', explode(',', $value));
        if (count($names) !== 2) {
            throw new QuerySpecException(sprintf('%s: geo-point names two fields, lat and lng', $readModel->name), '0009-E7');
        }
        foreach ($names as $name) {
            $field = $readModel->columns->field($name);
            if ($field === null || $field->jsonType !== 'number' || !in_array($name, $readModel->requiredColumns, true)) {
                throw new QuerySpecException(sprintf('%s: the geo-point field %s must be a required number', $readModel->name, $name), '0009-E7');
            }
        }

        return ['lat' => Str::snake($names[0]), 'lng' => Str::snake($names[1])];
    }

    /** @return array<string, string> facet field => row key */
    private static function facets(Query $query, ReadModel $readModel, bool $list): array
    {
        $value = $query->annotation('esdm-extensions.io/facets');
        if ($value === null || trim($value) === '') {
            return [];
        }
        if (!$list) {
            throw new QuerySpecException(sprintf('%s: a one-row query carries no facets', $query->name), '0009-E8');
        }
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $value))) as $name) {
            self::requireTextField($readModel, $name, '0009-E4', 'facet');
            $out[$name] = Str::snake($name);
        }

        return $out;
    }

    private static function requireTextField(ReadModel $readModel, string $name, string $code, string $what): void
    {
        $field = $readModel->columns->field($name);
        $text = $field !== null && ($field->jsonType === 'string'
            || ($field->jsonType === 'array' && ($field->element?->jsonType ?? 'string') === 'string'));
        if (!$text) {
            throw new QuerySpecException(sprintf('%s: the %s %s must be a string or a list of strings', $readModel->name, $what, $name), $code);
        }
    }

    /**
     * The text column a one-row query can fetch its rows by: the key of a key lookup, or the field
     * a constraint `row.<field> = <parameter>` pins. Null leaves the query reading every row.
     *
     * @param array<string, array<string, mixed>> $params
     * @return array{column: string, param: string}|null
     */
    private static function lookup(Query $query, ReadModel $readModel, array $params, ?string $keyLookup, string $key): ?array
    {
        if ($keyLookup !== null) {
            return self::isTextColumn($readModel, $key) ? ['column' => $key, 'param' => $keyLookup] : null;
        }
        foreach ($query->usesQueryParameters() ? $query->constraints : [] as $constraint) {
            $ast = Feel::parse($constraint['rule']);
            if ($ast['t'] !== 'bin' || $ast['op'] !== '=') {
                continue;
            }
            foreach ([[$ast['l'], $ast['r']], [$ast['r'], $ast['l']]] as [$field, $param]) {
                $isRow = $field['t'] === 'path' && ($field['target']['t'] ?? '') === 'id' && $field['target']['name'] === 'row';
                $isParam = $param['t'] === 'id' && ($params[$param['name']]['type'] ?? null) === 'string';
                if ($isRow && $isParam && self::isTextColumn($readModel, Str::snake((string) $field['property']))) {
                    return ['column' => Str::snake((string) $field['property']), 'param' => (string) $param['name']];
                }
            }
        }

        return null;
    }

    private static function isTextColumn(ReadModel $readModel, string $column): bool
    {
        foreach ($readModel->columns as $field) {
            if (Str::snake($field->name) === $column) {
                return $field->jsonType === 'string';
            }
        }

        return false;
    }

    private static function keyColumn(ReadModel $readModel): string
    {
        foreach ($readModel->columns as $column) {
            if ($column->isIdentity) {
                return Str::snake($column->name);
            }
        }
        $first = $readModel->columns->fields[0] ?? null;

        return $first !== null ? Str::snake($first->name) : 'id';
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
