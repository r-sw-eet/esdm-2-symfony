<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\Feature;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Lifecycle;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\ReadModel;

/** Every rule of the proposals over a resolved model. All run, so the author sees every finding at once. */
final class Gates
{
    public static function check(Model $model): Findings
    {
        $findings = new Findings();
        foreach ($model->aggregates() as $aggregate) {
            StateMachineRules::check($aggregate, $findings);
            AggregateRules::check($aggregate, $findings);
            foreach ($aggregate->commands as $command) {
                ValueRules::of($aggregate, $command, $findings);
            }
        }
        foreach ($model->features as $feature) {
            self::scenarios($model, $feature, $findings);
        }
        foreach ($model->policies as $policy) {
            Policies::plan($policy, $model, $findings);
        }
        foreach ($model->processManagers as $manager) {
            Processes::plan($manager, $model, $findings);
        }
        Boundaries::check($model, $findings);
        foreach ($model->boundedContexts as $context) {
            foreach ($context->readModels as $readModel) {
                Search::check($readModel, $findings);
                self::projections($model, $readModel, $findings);
            }
            foreach ($context->queries as $query) {
                $readModel = $context->readModel($query->readModel);
                if ($readModel === null) {
                    $findings->error(sprintf('core: query "%s": the read model "%s" does not exist in "%s"', $query->name, $query->readModel, $context->name));
                } else {
                    Queries::plan($query, $readModel, $findings);
                }
            }
        }
        Wiring::plan($model, $findings);
        $all = new Findings();
        $all->add($model->findings);
        $all->add($findings);

        return $all;
    }

    /** A projection of an event that does not exist would leave its rows as they are, and nobody would know why. */
    private static function projections(Model $model, ReadModel $readModel, Findings $findings): void
    {
        $fail = static fn (string $message, string ...$names) => $findings->error(sprintf('core: read model "%s": %s', $readModel->name, sprintf($message, ...$names)));
        $events = [];
        foreach ($readModel->projections as $projection) {
            $event = $model->aggregate($projection->boundedContext, $projection->aggregate)?->event($projection->event);
            if ($event === null) {
                $fail('the projected event "%s" does not exist in "%s"', $projection->event, $projection->boundedContext);
                continue;
            }
            $events[] = $event;
            foreach ($event->data as $field) {
                $column = $readModel->columns->field($field->name);
                $other = $column === null ? null : Type::mismatch(Type::ofSchema($field->schema), Type::ofSchema($column->schema));
                if ($other !== null) {
                    $fail('"%s" of "%s" %s, as the column of this name is', $field->name, $event->name, $other);
                }
            }
        }
        // rows that the first event keys by a field of its own are out of reach for an event without that field
        $key = $readModel->key();
        $creates = array_values(array_filter($events, static fn (Event $e): bool => $e->lifecycle === Lifecycle::Create));
        $keyed = ($creates[0] ?? $events[0] ?? null)?->data->has($key) === true;
        foreach ($events as $event) {
            if (!$event->data->has($key) && ($keyed || $model->aggregate($event->boundedContext, $event->aggregate)?->free === true)) {
                $fail('"%s" has no "%s", so it finds no row', $event->name, $key);
            }
        }
    }

    /** A command emits exactly the events it publishes; a further event is a cascade, which belongs in a policy. */
    private static function scenarios(Model $model, Feature $feature, Findings $findings): void
    {
        $commands = array_column($model->aggregate($feature->boundedContext, $feature->aggregate)->commands ?? [], null, 'name');
        foreach ($feature->scenarios as $scenario) {
            $fail = static fn (string $message, string ...$names) => $findings->error(sprintf('core: feature "%s": scenario "%s": %s', $feature->name, $scenario->name, sprintf($message, ...$names)));
            $command = $commands[$scenario->commandName] ?? null;
            if ($command === null) {
                $fail('the command "%s" does not exist', $scenario->commandName);
                continue;
            }
            foreach ($scenario->isRejection() ? [] : $scenario->thenEvents as $then) {
                if (!in_array($then->event, $command->publishes, true)) {
                    $fail('"%s" does not publish "%s"; a further event belongs in a policy', $command->name, $then->event);
                }
            }
        }
    }
}
