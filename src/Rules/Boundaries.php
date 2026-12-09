<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Boundary;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Lifecycle;
use Esdm\Generator\Model\Model;

/**
 * The rules of proposal 0007, and what a boundary is once they hold.
 *
 * @phpstan-type Comparison array{field: string, key: ?string, literal: mixed}
 * @phpstan-type Plan array{boundary: Boundary, consults: list<array{event: Event, conjuncts: list<list<Comparison>>}>, invariants: list<array{name: string, node: array<string, mixed>}>}
 */
final class Boundaries
{
    private const RESERVED_KEYS = ['event', 'events', 'type', 'data', 'item'];

    public static function check(Model $model, Findings $findings): void
    {
        self::plans($model, $findings);
        foreach (self::commands($model) as [$aggregate, $command]) {
            if ($command->boundary !== null) {
                self::boundCommand($model, $aggregate, $command, $findings);
            }
        }
        foreach (self::commands($model) as [$aggregate, $command]) {
            if ($command->allowedWhileBroken === []) {
                continue;
            }
            $allowed = self::allowances($model, $aggregate, $command);
            foreach (array_diff($command->allowedWhileBroken, $allowed['invariants'], ...array_values($allowed['boundaries'])) as $name) {
                $findings->error(sprintf('0002 E8: command "%s": allowed-while-broken names "%s", which is no invariant that judges it', $command->name, $name));
            }
        }
    }

    /** @return list<Plan> the boundaries whose rules are FEEL */
    public static function plans(Model $model, Findings $findings = new Findings()): array
    {
        return array_values(array_filter(array_map(static fn (Boundary $b): ?array => self::plan($b, $model, $findings), $model->boundaries)));
    }

    /** @return ?Boundary the one a command is bound to (0007 section 8) */
    public static function boundaryOf(Model $model, Command $command): ?Boundary
    {
        foreach ($model->boundaries as $boundary) {
            if ($boundary->name === $command->boundary && $boundary->boundedContext === $command->boundedContext) {
                return $boundary;
            }
        }

        return null;
    }

    /** Whether every write of the command is checked against the boundary: it is bound to it or publishes what it consults. */
    public static function judges(Boundary $boundary, Aggregate $aggregate, Command $command): bool
    {
        if ($command->boundary === $boundary->name && $command->boundedContext === $boundary->boundedContext) {
            return true;
        }
        foreach ($command->publishes as $name) {
            $event = $aggregate->event($name);
            if ($event !== null && $boundary->consults($event)) {
                return true;
            }
        }

        return false;
    }

    /** A command whose events delete the aggregate ends its rules with it. */
    public static function deletes(Aggregate $aggregate, Command $command): bool
    {
        foreach ($command->publishes as $name) {
            if ($aggregate->event($name)?->lifecycle === Lifecycle::Delete) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rules that do not stop a command while they are broken already (0002).
     *
     * @return array{invariants: list<string>, boundaries: array<string, list<string>>} of the aggregate, and per boundary
     */
    public static function allowances(Model $model, Aggregate $aggregate, Command $command): array
    {
        $named = static fn (array $rules): array => array_values(array_intersect(array_column($rules, 'name'), $command->allowedWhileBroken));
        $boundaries = [];
        foreach ($command->allowedWhileBroken === [] ? [] : self::plans($model) as $plan) {
            $names = self::judges($plan['boundary'], $aggregate, $command) ? $named($plan['invariants']) : [];
            if ($names !== []) {
                $boundaries[$plan['boundary']->name] = $names;
            }
        }

        return [
            // a create has no state before it that could be broken
            'invariants' => $command->lifecycle === Lifecycle::Create || self::deletes($aggregate, $command) ? [] : $named(AggregateRules::invariants($aggregate)),
            'boundaries' => $boundaries,
        ];
    }

    /** @return list<array{Aggregate, Command}> */
    private static function commands(Model $model): array
    {
        $out = [];
        foreach ($model->aggregates() as $aggregate) {
            foreach ($aggregate->commands as $command) {
                $out[] = [$aggregate, $command];
            }
        }

        return $out;
    }

    /** The gate of the commands bound to a boundary (0007 section 8), also for a boundary that is prose. */
    private static function boundCommand(Model $model, Aggregate $aggregate, Command $command, Findings $findings): void
    {
        $fail = static fn (string $code, string $message, string ...$names) => $findings->error(sprintf('0007 %s: command "%s": %s', $code, $command->name, sprintf($message, ...$names)));
        $boundary = self::boundaryOf($model, $command);
        if ($boundary === null) {
            $fail('E7', 'the boundary "%s" does not exist in "%s"', (string) $command->boundary, $command->boundedContext);

            return;
        }
        $keys = array_column($boundary->keys, null, 'name');
        foreach ($boundary->keys as $key) {
            $field = $command->data->field((string) $key['field']);
            if ($key['source'] !== 'command-payload') {
                continue;
            }
            if ($field === null) {
                $fail('E6', 'it has no "%s" for the key "%s"', (string) $key['field'], $key['name']);
            } elseif (!$field->required && !$field->hasDefault) {
                $fail('E6', '"%s" fills the key "%s" and is not required', $field->name, $key['name']);
            }
        }
        foreach ($command->publishes as $name) {
            foreach ($aggregate->event($name)->data ?? [] as $field) {
                $given = $command->data->field($field->name);
                $key = $keys[$field->name] ?? null;
                if ($field->required && !$field->hasDefault && $key === null && ($given === null || (!$given->required && !$given->hasDefault))) {
                    $fail('E9', 'nothing fills the required "%s" of "%s"', $field->name, $name);
                }
                $source = $given ?? (($key['source'] ?? null) === 'command-payload' ? $command->data->field((string) $key['field']) : null);
                $type = $source !== null ? Type::ofSchema($source->schema) : ($key === null ? Type::ANY : ['is' => 'string']);
                $other = Type::mismatch($type, Type::ofSchema($field->schema));
                if ($other !== null) {
                    $fail('E9', 'what fills "%s" of "%s" %s', $field->name, $name, $other);
                }
            }
        }
    }

    /** @return ?Plan null for a boundary whose rules are prose */
    private static function plan(Boundary $boundary, Model $model, Findings $findings): ?array
    {
        $at = static fn (string $code, string $message, string ...$names): string => sprintf('0007 %s: boundary "%s": %s', $code, $boundary->name, sprintf($message, ...$names));
        $fail = static fn (string $code, string $message, string ...$names) => $findings->error($at($code, $message, ...$names));
        if (!$boundary->feel) {
            $findings->warning($at('W4', 'its rules are prose, so it is not compiled and checks nothing'));

            return null;
        }
        $keys = $boundary->keyNames();
        foreach ($boundary->keys as $key) {
            if (in_array($key['name'], self::RESERVED_KEYS, true) || str_contains($key['name'], '-')) {
                $fail('E3', 'key "%s" cannot be used in FEEL', $key['name']);
            }
            if ($key['source'] === 'generated' && $key['generator'] !== 'uuid') {
                $fail('E8', 'key "%s" names the generator "%s", only "uuid" is known', $key['name'], (string) $key['generator']);
            }
        }
        $keyTypes = self::keyTypes($boundary, $model);
        $open = array_fill_keys($keys, Type::ANY);

        $consults = $seen = $compared = [];
        foreach ($boundary->consults as ['ref' => $ref, 'criteria' => $criteria]) {
            if (isset($seen[$ref->event])) {
                $fail('E4', 'event "%s" is consulted twice', $ref->event);
            }
            $seen[$ref->event] = true;
            if ($ref->boundedContext !== $boundary->boundedContext) {
                $fail('E5', 'event "%s" lies in another bounded context', $ref->event);
            }
            $event = $model->event($ref);
            if ($event === null) {
                $fail('E1', 'consulted event "%s" does not exist', $ref->event);
                continue;
            }
            $fields = Type::scopeOf($event->data);
            try {
                [$node, $errors] = Feel::read($criteria, ['event' => ['is' => 'object', 'of' => $fields]] + $keyTypes + $open, 'predicate');
                $conjuncts = $node === null ? [] : self::alternatives($node, $event, $keys);
                if ($errors !== []) {
                    throw new FeelException(implode(', ', $errors));
                }
            } catch (FeelException $e) {
                $fail('E1', 'criteria of "%s": %s', $ref->event, $e->getMessage());
                continue;
            }
            foreach (array_merge(...$conjuncts) as $comparison) {
                if ($comparison['key'] !== null) {
                    $compared[$comparison['key']] = true;
                    // a key is what it is compared with: the next criteria and the invariants see its type
                    $keyTypes[$comparison['key']] ??= $fields[$comparison['field']];
                }
            }
            $consults[] = ['event' => $event, 'conjuncts' => $conjuncts];
        }

        $item = ['is' => 'object', 'of' => [
            'type' => ['is' => 'string', 'values' => array_map(static fn (array $c): string => $c['ref']->event, $boundary->consults)],
            'data' => ['is' => 'object', 'of' => Type::union(array_map(static fn (array $c): array => Type::scopeOf($c['event']->data), $consults))],
        ]];
        $invariants = [];
        foreach ($boundary->invariants as $invariant) {
            [$node, $errors] = Feel::read($invariant->rule, ['events' => ['is' => 'list', 'item' => $item]] + $keyTypes + $open, 'predicate');
            foreach ($errors as $error) {
                $fail('E2', 'invariant "%s": %s', $invariant->name, $error);
            }
            if ($node !== null) {
                $invariants[] = ['name' => $invariant->name, 'node' => $node];
                if (Feel::readsClock($node)) {
                    $findings->warning($at('W5', 'invariant "%s" reads the clock, so time alone can break it', $invariant->name));
                }
            }
        }

        if ($boundary->invariants === []) {
            $findings->warning($at('W1', 'no invariants, so it checks nothing'));
        }
        $fromAggregates = false;
        foreach ($consults as ['event' => $event]) {
            $publishers = array_filter(self::commands($model), static fn (array $c): bool => $c[0]->event($event->name) === $event && in_array($event->name, $c[1]->publishes, true));
            if ($publishers === []) {
                $findings->warning($at('W2', 'no command publishes "%s"', $event->name));
            }
            $fromAggregates = $fromAggregates || array_filter($publishers, static fn (array $c): bool => $c[1]->boundary !== $boundary->name) !== [];
        }
        foreach ($fromAggregates ? $boundary->keys : [] as $key) {
            if ($key['source'] === 'command-payload' && !isset($compared[$key['name']])) {
                $findings->warning($at('W3', 'key "%s" appears in no criteria, so a command of an aggregate cannot fill it', $key['name']));
            }
        }

        return ['boundary' => $boundary, 'consults' => $consults, 'invariants' => $invariants];
    }

    /**
     * The types the sources of the keys tell; a key the criteria compare takes the type of that event field else.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function keyTypes(Boundary $boundary, Model $model): array
    {
        $scopes = [[]];
        foreach ($boundary->keys as $key) {
            if ($key['source'] !== 'command-payload') {
                $scopes[0][$key['name']] = ['is' => 'string'];
            }
        }
        foreach (self::commands($model) as [, $command]) {
            $scope = [];
            foreach (self::boundaryOf($model, $command) === $boundary ? $boundary->keys : [] as $key) {
                $field = $key['field'] === null ? null : $command->data->field($key['field']);
                if ($field !== null) {
                    $scope[$key['name']] = Type::ofSchema($field->schema);
                }
            }
            $scopes[] = $scope;
        }

        return Type::union($scopes);
    }

    /**
     * The criteria as a disjunction of conjunctions of `event.<field> = <key or literal>`.
     *
     * @param array<string, mixed> $node
     * @param list<string> $keys
     * @return list<list<Comparison>>
     */
    private static function alternatives(array $node, Event $event, array $keys): array
    {
        if ($node['t'] === 'or') {
            return [...self::alternatives($node['l'], $event, $keys), ...self::alternatives($node['r'], $event, $keys)];
        }
        if ($node['t'] === 'and') {
            $out = [];
            foreach (self::alternatives($node['l'], $event, $keys) as $a) {
                foreach (self::alternatives($node['r'], $event, $keys) as $b) {
                    $out[] = [...$a, ...$b];
                }
            }

            return $out;
        }
        if ($node['t'] !== 'bin' || $node['op'] !== '=') {
            throw new FeelException('only "=" comparisons are allowed');
        }
        $isField = static fn (array $n): bool => $n['t'] === 'path' && $n['target']['t'] === 'id' && $n['target']['name'] === 'event';
        [$left, $right] = $isField($node['l']) ? [$node['l'], $node['r']] : [$node['r'], $node['l']];
        if (!$isField($left)) {
            throw new FeelException('a comparison needs event.<field> on one side');
        }
        $field = (string) $left['property'];
        if (!$event->data->has($field)) {
            throw new FeelException(sprintf('"%s" has no data property "%s"', $event->name, $field));
        }
        if ($right['t'] === 'id') {
            if (!in_array($right['name'], $keys, true)) {
                throw new FeelException(sprintf('"%s" is not a key of identifiedBy', $right['name']));
            }

            return [[['field' => $field, 'key' => (string) $right['name'], 'literal' => null]]];
        }
        if (in_array($right['t'], ['str', 'num', 'bool'], true)) {
            return [[['field' => $field, 'key' => null, 'literal' => $right['v']]]];
        }
        throw new FeelException('the other side must be a key or a literal');
    }
}
