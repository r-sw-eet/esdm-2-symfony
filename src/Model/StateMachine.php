<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/**
 * Aggregate lifecycle (proposal 0001): states + transitions (evolve) + admits
 * (decide). `admits[].when` carries an optional FEEL predicate (proposal 0002).
 */
final class StateMachine
{
    /**
     * @param list<State>      $states
     * @param list<Transition> $transitions
     * @param list<Admit>      $admits
     * @param list<string>     $neutral events that leave the machine where it is
     */
    public function __construct(
        public readonly string $boundedContext,
        public readonly string $aggregate,
        public readonly string $initial,
        public readonly array $states,
        public readonly array $transitions,
        public readonly array $admits,
        public readonly array $neutral = [],
        public readonly string $name = '',
    ) {
    }

    /** Target state for an event, or null if the event is state-neutral. */
    public function transitionTarget(string $event): ?string
    {
        foreach ($this->transitions as $transition) {
            if ($transition->event === $event) {
                return $transition->to;
            }
        }

        return null;
    }

    public function admitFor(string $command): ?Admit
    {
        foreach ($this->admits as $admit) {
            if ($admit->command === $command) {
                return $admit;
            }
        }

        return null;
    }

    /** @return list<string> the `from` of the command, or every state that is not final (0001 section 2) */
    public function admissibleFrom(string $command): array
    {
        $from = $this->admitFor($command)->from ?? [];

        return $from !== [] ? $from : array_values(array_map(
            static fn (State $s): string => $s->name,
            array_filter($this->states, static fn (State $s): bool => !$s->final),
        ));
    }

    /** @return list<string> */
    public function stateNames(): array
    {
        return array_map(static fn (State $s): string => $s->name, $this->states);
    }
}
