<?php

declare(strict_types=1);

namespace App\Shared\Process;

/** One process manager as the generator compiled it (proposal 0006): its rules, nothing of the store. */
interface ProcessDefinition
{
    public function name(): string;

    /** @return array<string, string> store event type => model event name, for every feed event */
    public function feedTypes(): array;

    /** @return array<string, string> command name => its type (`<domain>.<aggregate>.<command>`), for every emit */
    public function commandTypes(): array;

    public function startsWith(string $event): bool;

    public function correlationField(): string;

    /** @return array<string, mixed> each property's default or null, the correlation property set to the key */
    public function initialState(string $key): array;

    /** Whether the model has a reaction for `event:<name>` or `timer:<name>`. */
    public function reacts(string $trigger): bool;

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed>|null $event the trigger event's data, null for a timer
     */
    public function condition(string $trigger, array $state, ?array $event): bool;

    /**
     * @param array<string, mixed> $state the state before the reaction
     * @param array<string, mixed>|null $event
     * @return array<string, mixed> the new values, evaluated against the old state
     */
    public function set(string $trigger, array $state, ?array $event): array;

    /** @return list<string> */
    public function cancelTimers(string $trigger): array;

    /** @return list<string> */
    public function setTimers(string $trigger): array;

    /**
     * The due time of an armed timer, or null when an `at` property is null.
     *
     * @param array<string, mixed> $state the new state
     */
    public function due(string $timer, array $state, \DateTimeImmutable $triggerTime): ?\DateTimeImmutable;

    /**
     * Each command of the reaction's `emits` with its payload, or null when it is not sent.
     *
     * @param array<string, mixed> $state the new state
     * @param array<string, mixed>|null $event
     * @return list<array{0: string, 1: array<string, mixed>|null}>
     */
    public function emit(string $trigger, array $state, ?array $event): array;

    /** @param array<string, mixed> $state */
    public function ends(array $state): bool;
}
