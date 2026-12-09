<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Lifecycle;
use Esdm\Generator\Model\State;
use Esdm\Generator\Model\Transition;

/**
 * The rules of proposal 0001 over a resolved aggregate. `esdm lint` sees raw files only, so the generator runs them;
 * the checks of the document itself (E1, E7, E9 for two machines, E10) sit in the model factory.
 */
final class StateMachineRules
{
    public static function check(Aggregate $aggregate, Findings $findings): void
    {
        $machine = $aggregate->stateMachine;
        if ($machine === null) {
            return;
        }
        $at = static fn (string $code, string $message, string ...$names): string => sprintf('0001 %s: state machine "%s": %s', $code, $machine->name, sprintf($message, ...$names));
        $fail = static fn (string $code, string $message, string ...$names) => $findings->error($at($code, $message, ...$names));

        $states = $machine->stateNames();
        $finals = array_map(static fn (State $s): string => $s->name, array_filter($machine->states, static fn (State $s): bool => $s->final));
        $moves = array_map(static fn (Transition $t): string => $t->event, $machine->transitions);
        $commands = array_map(static fn (Command $c): string => $c->name, $aggregate->commands);
        $creates = array_map(static fn (Command $c): string => $c->name, array_filter($aggregate->commands, static fn (Command $c): bool => $c->lifecycle === Lifecycle::Create));

        foreach ([...$moves, ...$machine->neutral] as $event) {
            if ($aggregate->event($event) === null) {
                $fail('E2', '"%s" is not an event of "%s"', $event, $aggregate->name);
            }
        }
        if (!in_array($machine->initial, $states, true)) {
            $fail('E4', 'the initial state "%s" is not declared', $machine->initial);
        }
        foreach ($machine->transitions as $transition) {
            if (!in_array($transition->to, $states, true)) {
                $fail('E4', 'the transition on "%s" leads to the undeclared state "%s"', $transition->event, $transition->to);
            }
        }
        foreach ($machine->admits as $admit) {
            if (!in_array($admit->command, $commands, true)) {
                $fail('E3', '"%s" is not a command of "%s"', $admit->command, $aggregate->name);
            }
            foreach ($admit->from as $from) {
                if (!in_array($from, $states, true)) {
                    $fail('E4', '"%s" starts from the undeclared state "%s"', $admit->command, $from);
                }
                if (in_array($from, $finals, true) && !in_array($admit->command, $creates, true)) {
                    $fail('E5', '"%s" starts from the final state "%s"', $admit->command, $from);
                }
            }
        }
        $reachable = [$machine->initial, ...array_map(static fn (Transition $t): string => $t->to, $machine->transitions)];
        foreach (array_diff($states, $reachable) as $state) {
            $fail('E6', 'no transition leads to the state "%s"', $state);
        }
        foreach (self::twice($moves) as $event) {
            $fail('E8', '"%s" has more than one transition', $event);
        }
        foreach (array_unique(array_intersect($machine->neutral, $moves)) as $event) {
            $fail('E8', '"%s" is neutral and has a transition', $event);
        }
        foreach (self::twice(array_column($machine->admits, 'command')) as $command) {
            $fail('E9', '"%s" stands under admits more than once', $command);
        }
        foreach (self::twice($states) as $state) {
            $fail('E9', 'the state "%s" is declared more than once', $state);
        }
        foreach ($aggregate->events as $event) {
            // a creating event without a transition leads to the initial state
            if ($event->lifecycle !== Lifecycle::Create && !in_array($event->name, [...$moves, ...$machine->neutral], true)) {
                $findings->warning($at('W1', '"%s" has no transition and is not neutral', $event->name));
            }
        }
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function twice(array $names): array
    {
        return array_map(strval(...), array_keys(array_filter(array_count_values($names), static fn (int $n): bool => $n > 1)));
    }
}
