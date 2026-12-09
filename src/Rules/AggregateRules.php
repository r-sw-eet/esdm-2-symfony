<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Lifecycle;

/**
 * The rules about one aggregate: its invariants and guards (0002), and what fills its events.
 *
 * @phpstan-import-type CompiledRule from NamedRules
 */
final class AggregateRules
{
    public static function check(Aggregate $aggregate, Findings $findings): void
    {
        self::guards($aggregate, $findings);
        if (!$aggregate->free) {
            self::events($aggregate, $findings);
        }
        self::invariants($aggregate, $findings);
    }

    /** @return list<CompiledRule> the invariants that are FEEL, in the order of the model */
    public static function invariants(Aggregate $aggregate, Findings $findings = new Findings()): array
    {
        $where = sprintf('aggregate "%s"', $aggregate->name);
        $rules = NamedRules::compiled($where, 'invariant', $aggregate->invariants, [Feel::stateScope($aggregate)], $findings);
        foreach ($aggregate->invariants as $invariant) {
            foreach ($invariant->feel ? self::neverSet($aggregate, $invariant->rule) : [] as $field) {
                $findings->error(sprintf('0002 E7: %s: invariant "%s": no event sets "%s" and it has no default', $where, $invariant->name, $field));
            }
        }
        foreach ($rules as ['name' => $name, 'node' => $node]) {
            if (Feel::readsClock($node)) {
                $findings->warning(sprintf('0002 W4: %s: invariant "%s" reads the clock, so time alone can break it', $where, $name));
            }
        }

        return $rules;
    }

    /** The guards of the state machine: `admits[].when` is always FEEL. */
    private static function guards(Aggregate $aggregate, Findings $findings): void
    {
        foreach ($aggregate->stateMachine->admits ?? [] as $admit) {
            if ($admit->when === null) {
                continue;
            }
            $at = sprintf('state machine "%s": when of "%s"', $aggregate->stateMachine->name, $admit->command);
            [$node, $errors] = Feel::read($admit->when, Feel::stateScope($aggregate), 'predicate');
            foreach ($errors as $error) {
                $findings->error(sprintf('%s: %s: %s', Feel::code($node, $error), $at, $error));
            }
            foreach (self::neverSet($aggregate, $admit->when) as $field) {
                $findings->error(sprintf('0002 E7: %s: no event sets "%s" and it has no default', $at, $field));
            }
        }
    }

    /** @return list<string> the state fields a rule reads that nothing ever sets: such a rule would judge null for ever */
    private static function neverSet(Aggregate $aggregate, string $rule): array
    {
        $scope = Feel::stateScope($aggregate);
        if (Feel::read($rule, $scope, 'predicate')[1] !== []) {
            return [];
        }
        $out = [];
        foreach ($aggregate->nonIdentityState() as $field) {
            $set = array_filter($aggregate->events, static fn (Event $e): bool => $e->lifecycle !== Lifecycle::Delete && $e->data->has($field->name)) !== [];
            if ($set || $field->hasDefault || ($field->name === 'status' && $aggregate->stateMachine !== null)) {
                continue;
            }
            if (Feel::read($rule, array_diff_key($scope, [$field->name => true]), 'predicate')[1] !== []) {
                $out[] = $field->name;
            }
        }

        return $out;
    }

    /** Whether the state has a field from the first event on: by its default, or every event that creates carries it. */
    private static function setByCreate(Aggregate $aggregate, string $name): bool
    {
        $field = $aggregate->state->field($name);
        if ($field === null || $field->hasDefault || ($name === 'status' && $aggregate->stateMachine !== null)) {
            return $field !== null;
        }
        foreach ($aggregate->events as $event) {
            $given = $event->data->field($name);
            if ($event->lifecycle === Lifecycle::Create && ($given === null || (!$given->required && !$given->hasDefault))) {
                return false;
            }
        }

        return true;
    }

    /**
     * A required event field takes a value of the command, of the state or its default; nothing else may stand in for
     * it. Whatever gives the value has the type of the field, and so has the state field that takes it.
     */
    private static function events(Aggregate $aggregate, Findings $findings): void
    {
        foreach ($aggregate->commands as $command) {
            $creates = $command->lifecycle === Lifecycle::Create;
            foreach ($command->publishes as $name) {
                foreach ($aggregate->event($name)->data ?? [] as $field) {
                    if ($field->name === $aggregate->identityField) {
                        continue;
                    }
                    $given = $command->data->field($field->name);
                    $source = $given ?? ($creates ? null : $aggregate->state->field($field->name));
                    $other = $source === null ? null : self::differs($source, $field);
                    if ($other !== null) {
                        $findings->error(sprintf('core: command "%s": "%s" %s, as "%s" has it', $command->name, $field->name, $other, $name));
                    }
                    $filled = !$field->required || $field->hasDefault
                        || ($given !== null ? $given->required || $given->hasDefault : !$creates && self::setByCreate($aggregate, $field->name));
                    if (!$filled) {
                        $findings->error(sprintf('core: command "%s": nothing fills the required "%s" of "%s"', $command->name, $field->name, $name));
                    }
                }
            }
        }
        foreach ($aggregate->events as $event) {
            foreach ($event->data as $field) {
                $target = $field->name === $aggregate->identityField ? null : $aggregate->state->field($field->name);
                $other = $target === null ? null : self::differs($field, $target);
                if ($other !== null) {
                    $findings->error(sprintf('core: event "%s": "%s" %s, as the state of "%s" has it', $event->name, $field->name, $other, $aggregate->name));
                }
            }
        }
    }

    private static function differs(Field $from, Field $to): ?string
    {
        return Type::mismatch(Type::ofSchema($from->schema), Type::ofSchema($to->schema));
    }
}
