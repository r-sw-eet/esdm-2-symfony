<?php

declare(strict_types=1);

namespace Esdm\Generator\Lint;

use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\StateMachine;

/**
 * 0001 "esdm lint rules this enables": the rule set over a resolved aggregate state machine. The core
 * `esdm lint` sees raw files only, so the generator runs these on the resolved model.
 */
final class StateMachineRules
{
    /** @return list<string> each violation as `0001 <severity> <aggregate>: <message>`, errors first */
    public static function errors(Aggregate $aggregate, StateMachine $machine): array
    {
        $errors = [];
        $warnings = [];
        $at = static fn (string $severity, string $message): string => sprintf('0001 %s %s.%s: %s', $severity, $machine->aggregate, $aggregate->name, $message);
        $where = $machine->boundedContext === 'default' ? '' : ' in ' . $machine->boundedContext;

        $stateNames = $machine->stateNames();
        $eventNames = array_map(static fn ($e): string => $e->name, $aggregate->events);
        $commandNames = array_map(static fn ($c): string => $c->name, $aggregate->commands);

        if (!in_array($machine->initial, $stateNames, true)) {
            $errors[] = $at('error', sprintf('initial state "%s" is not declared%s', $machine->initial, $where));
        }
        foreach ($machine->transitions as $transition) {
            if (!in_array($transition->event, $eventNames, true)) {
                $errors[] = $at('error', sprintf('transition "on: %s" names an event the aggregate does not emit', $transition->event));
            }
            if (!in_array($transition->to, $stateNames, true)) {
                $errors[] = $at('error', sprintf('transition "on: %s" targets undeclared state "%s"', $transition->event, $transition->to));
            }
        }

        $finalStates = [];
        foreach ($machine->states as $state) {
            if ($state->final) {
                $finalStates[] = $state->name;
            }
        }
        foreach ($machine->admits as $admit) {
            if (!in_array($admit->command, $commandNames, true)) {
                $errors[] = $at('error', sprintf('admit "%s" names a command the aggregate does not have', $admit->command));
            }
            foreach ($admit->from as $from) {
                if (!in_array($from, $stateNames, true)) {
                    $errors[] = $at('error', sprintf('admit "%s" starts from undeclared state "%s"', $admit->command, $from));
                }
                if (in_array($from, $finalStates, true)) {
                    $errors[] = $at('error', sprintf('admit "%s" starts from final state "%s"', $admit->command, $from));
                }
            }
        }

        $reachable = [$machine->initial => true];
        foreach ($machine->transitions as $transition) {
            $reachable[$transition->to] = true;
        }
        foreach ($machine->states as $state) {
            if (!isset($reachable[$state->name])) {
                $errors[] = $at('error', sprintf('state "%s" is unreachable from "%s"', $state->name, $machine->initial));
            }
        }

        $emitted = [];
        foreach ($aggregate->commands as $command) {
            foreach ($command->publishes as $event) {
                $emitted[$event] = true;
            }
        }
        foreach ($aggregate->events as $event) {
            if (isset($emitted[$event->name]) && $machine->transitionTarget($event->name) === null) {
                $warnings[] = $at('warning', sprintf('event "%s" appears in no transition and is not declared state-neutral', $event->name));
            }
        }

        $seen = [];
        foreach ($machine->transitions as $transition) {
            $seen[$transition->to] = ($seen[$transition->to] ?? 0) + 1;
        }
        foreach ($seen as $to => $count) {
            if ($count > 1) {
                $warnings[] = $at('warning', sprintf('%d unconditional transitions target "%s"', $count, $to));
            }
        }

        return [...$errors, ...$warnings];
    }
}
