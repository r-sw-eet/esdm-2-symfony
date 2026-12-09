<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Mapping;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\Field;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\Policy;
use Esdm\Generator\Support\Str;

/**
 * The rules of proposal 0005, and what a policy is once they hold: every handled event sends every command, in the
 * order of `emits`.
 *
 * @phpstan-import-type CompiledRule from NamedRules
 * @phpstan-type Plan array{name: string, handles: list<array{Aggregate, Event}>, emits: list<array{Aggregate, Command}>, mapping: array<string, array<string, mixed>>, constraints: list<CompiledRule>}
 */
final class Policies
{
    /** @return Plan */
    public static function plan(Policy $policy, Model $model, Findings $findings = new Findings()): array
    {
        $fail = static fn (string $code, string $message, string ...$names) => $findings->error(sprintf('0005 %s: policy "%s": %s', $code, $policy->name, sprintf($message, ...$names)));
        $handles = $emits = [];
        foreach ($policy->handles as $ref) {
            $event = $model->event($ref);
            if ($event === null) {
                $fail('E7', 'the event "%s" of "%s" does not exist', $ref->event, $ref->boundedContext);
                continue;
            }
            $handles[] = [$model->aggregate($ref->boundedContext, $ref->aggregate), $event];
        }
        foreach ($policy->emits as $ref) {
            $target = $model->command($ref);
            if ($target === null) {
                $fail('E7', 'the command "%s" of "%s" does not exist', $ref->command, $ref->boundedContext);
                continue;
            }
            $emits[] = $target;
        }

        $scopes = array_map(static fn (array $h): array => Type::scopeOf($h[1]->data), $handles);
        $mapping = [];
        if ($policy->mapping === '') {
            self::convention($handles, $emits, $fail);
        } elseif (count($policy->emits) > 1) {
            $fail('E5', 'a mapping fits one command, the policy sends %s', (string) count($policy->emits));
        } elseif ($emits !== []) {
            $mapping = self::mapping($policy->mapping, $emits[0][1], $scopes, $fail);
        }

        return [
            'name' => $policy->name,
            'handles' => $handles,
            'emits' => $emits,
            'mapping' => $mapping,
            'constraints' => NamedRules::compiled(sprintf('policy "%s"', $policy->name), 'constraint', $policy->constraints, $scopes, $findings),
        ];
    }

    /**
     * The event field the default convention gives a command field: the one of its name, and for `<aggregate>Id` the
     * identity of the handled aggregate.
     */
    public static function conventional(Aggregate $aggregate, Event $event, string $name): ?Field
    {
        return $event->data->field(!$aggregate->free && $name === Str::camel($aggregate->name) . 'Id' ? $aggregate->identityField : $name);
    }

    /**
     * @param list<array<string, array<string, mixed>>> $scopes
     * @return array<string, array<string, mixed>>
     */
    private static function mapping(string $text, Command $command, array $scopes, \Closure $fail): array
    {
        try {
            $mapping = Mapping::parse($text);
        } catch (FeelException $e) {
            $fail('E4', '%s', $e->getMessage());

            return [];
        }
        foreach (array_keys($mapping) as $key) {
            if (!$command->data->has((string) $key)) {
                $fail('E1', '"%s" is not a field of the command "%s"', (string) $key, $command->name);
            }
        }
        // each event on its own, then the common scope: that last check tells the filters their names
        $errors = [];
        foreach ([...$scopes, Type::common($scopes)] as $scope) {
            array_push($errors, ...Mapping::check($mapping, $scope, Type::scopeOf($command->data)));
        }
        foreach (array_unique($errors) as $error) {
            $fail('E3', '%s', $error);
        }
        foreach ($command->data as $field) {
            if ($field->required && !$field->hasDefault && !isset($mapping[$field->name])) {
                $fail('E2', 'the mapping does not fill "%s", which "%s" requires', $field->name, $command->name);
            }
        }

        return $mapping;
    }

    /**
     * @param list<array{Aggregate, Event}> $handles
     * @param list<array{Aggregate, Command}> $emits
     */
    private static function convention(array $handles, array $emits, \Closure $fail): void
    {
        foreach ($handles as [$aggregate, $event]) {
            foreach ($emits as [, $command]) {
                foreach ($command->data as $field) {
                    $given = self::conventional($aggregate, $event, $field->name);
                    if ($given === null) {
                        if ($field->required && !$field->hasDefault) {
                            $fail('E2', 'nothing fills "%s" of "%s" when "%s" happens', $field->name, $command->name, $event->name);
                        }
                        continue;
                    }
                    $other = Type::mismatch(Type::ofSchema($given->schema), Type::ofSchema($field->schema));
                    if ($other !== null) {
                        $fail('E3', '"%s" of "%s" %s, as "%s" of "%s" is', $given->name, $event->name, $other, $field->name, $command->name);
                    }
                }
            }
        }
    }
}
