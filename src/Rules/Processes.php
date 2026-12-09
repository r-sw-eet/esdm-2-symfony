<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Feel\Checker;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Aggregate;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\EventRef;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\Lifecycle;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\ProcessManager;

/**
 * The rules of proposal 0006, and what a process manager is once they hold. A value of `emit` is a node of kind `null`,
 * `ctx` or `cond` over both.
 *
 * @phpstan-type Node array<string, mixed>
 * @phpstan-type Reaction array{event: ?Event, timer: ?string, condition: ?Node, set: array<string, Node>, setTimers: list<string>, cancelTimers: list<string>, emits: list<array{aggregate: Aggregate, command: Command, value: Node}>}
 * @phpstan-type Plan array{manager: ProcessManager, feed: array<string, Event>, starts: list<Event>, ends: list<Node>, reactions: list<Reaction>}
 */
final class Processes
{
    private const UNITS = ['seconds', 'minutes', 'hours', 'days', 'weeks', 'months', 'years'];

    /** @var array<string, Event> by type */
    private array $feed = [];

    /** @var list<array{node: Node, where: string, event: ?Event}> every expression, to find what it reads */
    private array $read = [];

    private function __construct(private readonly ProcessManager $manager, private readonly Model $model, private readonly Findings $findings)
    {
    }

    /** @return ?Plan null for a process manager whose rules are prose */
    public static function plan(ProcessManager $manager, Model $model, Findings $findings = new Findings()): ?array
    {
        return (new self($manager, $model, $findings))->resolved();
    }

    private function fail(string $code, string $message, string ...$names): void
    {
        $this->findings->error($this->at($code, $message, ...$names));
    }

    private function warn(string $code, string $message, string ...$names): void
    {
        $this->findings->warning($this->at($code, $message, ...$names));
    }

    private function at(string $code, string $message, string ...$names): string
    {
        return sprintf('0006 %s: process manager "%s": %s', $code, $this->manager->name, sprintf($message, ...$names));
    }

    /** @return ?Plan */
    private function resolved(): ?array
    {
        $manager = $this->manager;
        if (!$manager->feel) {
            $this->warn('W5', 'its rules are prose, so it is not compiled');

            return null;
        }
        if ($manager->deliveryGuarantee !== 'at-least-once' || $manager->idempotencyOwner !== 'self') {
            $this->fail('E9', 'only deliveryGuarantee at-least-once with idempotency.owner self is compiled');
        }
        if ($manager->correlationSource !== 'event-field') {
            $this->fail('E9', 'only correlatedBy.source event-field is known');
        }
        $starts = array_values(array_filter(array_map($this->event(...), $manager->startsWhen)));
        $this->timers();
        $reactions = $this->reactions();
        $ends = [];
        foreach ($manager->endsWhen as $end) {
            try {
                $node = Feel::parse($end->rule);
                $this->bind($node, 'endsWhen ' . $end->name, null, 'E8', 'predicate');
                $ends[] = $node;
            } catch (FeelException $e) {
                $this->fail('E8', 'endsWhen %s: %s', $end->name, $e->getMessage());
            }
        }
        $this->neverSet($reactions);
        $this->warnings($starts, $reactions);

        return ['manager' => $manager, 'feed' => $this->feed, 'starts' => $starts, 'ends' => $ends, 'reactions' => $reactions];
    }

    private function event(EventRef $ref): ?Event
    {
        $event = $this->model->event($ref);
        if ($event === null) {
            $this->fail('E1', 'event "%s" does not exist', $ref->event);

            return null;
        }
        $field = $event->data->field($this->manager->correlationField);
        if ($field === null) {
            $this->fail('E1', '"%s" is not a data property of "%s"', $this->manager->correlationField, $event->name);
        } elseif (!$field->required) {
            $this->fail('E1', '"%s" is not required in "%s"', $field->name, $event->name);
        }

        return $this->feed[$event->type] = $event;
    }

    private function timers(): void
    {
        foreach ($this->manager->timers as ['name' => $name, 'after' => $after, 'at' => $at]) {
            if ($at !== null) {
                $field = $this->manager->state->field($at);
                if ($field === null || $field->jsonType !== 'string' || ($field->schema['format'] ?? null) !== 'date-time') {
                    $this->fail('E3', 'timer "%s" reads "%s", not a date-time string', $name, $at);
                }
            }
            if ($after !== null && !in_array($after['unit'], self::UNITS, true)) {
                $this->fail('E3', 'timer "%s" has the unit "%s"', $name, $after['unit']);
            }
        }
    }

    /** @return list<Reaction> */
    private function reactions(): array
    {
        $triggers = $out = [];
        foreach ($this->manager->reactions as $reaction) {
            $event = $reaction['event'] === null ? null : $this->event($reaction['event']);
            $trigger = $event !== null ? 'event:' . $event->type : 'timer:' . $reaction['timer'];
            if (isset($triggers[$trigger])) {
                $this->fail('E4', 'trigger %s appears in more than one reaction', $trigger);
            }
            $triggers[$trigger] = true;
            foreach ([...($reaction['timer'] === null ? [] : [$reaction['timer']]), ...$reaction['setTimers'], ...$reaction['cancelTimers']] as $timer) {
                if ($this->manager->timer($timer) === null) {
                    $this->fail('E2', 'timer "%s" is not declared', $timer);
                }
            }
            $where = 'reaction on ' . $trigger;
            try {
                $plan = $this->reaction($reaction, $event, $where, Feel::parseContext($reaction['rule']));
            } catch (FeelException $e) {
                $this->fail('E5', '%s: %s', $where, $e->getMessage());
                continue;
            }
            $out[] = $plan;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $reaction
     * @param array<string, Node> $rule
     * @return Reaction
     */
    private function reaction(array $reaction, ?Event $event, string $where, array $rule): array
    {
        $types = Type::scopeOf($this->manager->state);
        $plan = [
            'event' => $event,
            'timer' => $reaction['timer'],
            'condition' => null,
            'set' => [],
            'setTimers' => $reaction['setTimers'],
            'cancelTimers' => $reaction['cancelTimers'],
            'emits' => [],
        ];
        foreach ($rule as $key => $value) {
            if ($key === 'condition') {
                $this->bind($value, $where . ': condition', $event, 'E5', 'predicate');
                $plan['condition'] = $value;
            } elseif ($key === 'set') {
                foreach (self::entries($value, 'set is a context of state properties') as $property => $node) {
                    if (!isset($types[$property])) {
                        $this->fail('E5', '%s: set names "%s", not a state property', $where, (string) $property);
                    }
                    $this->bind($node, $where . ': set ' . $property, $event, 'E7', $types[$property] ?? 'value');
                    $plan['set'][$property] = $node;
                }
            } elseif ($key === 'emit') {
                $plan['emits'] = $this->emits($reaction, $event, $where, self::entries($value, 'emit is a context of commands'));
            } else {
                $this->fail('E5', '%s: "%s" is not condition, set or emit', $where, (string) $key);
            }
        }
        if ($reaction['emits'] !== [] && !isset($rule['emit'])) {
            $names = implode(', ', array_map(static fn ($ref): string => '"' . $ref->command . '"', $reaction['emits']));
            $this->fail('E6', '%s: the rule has no emit entry for %s', $where, $names);
        }

        return $plan;
    }

    /**
     * @param Node $node
     * @return array<string, Node>
     */
    private static function entries(array $node, string $else): array
    {
        return $node['t'] === 'ctx' ? $node['entries'] : throw new FeelException($else);
    }

    /**
     * @param array<string, mixed> $reaction
     * @param array<string, Node> $emit
     * @return list<array{aggregate: Aggregate, command: Command, value: Node}>
     */
    private function emits(array $reaction, ?Event $event, string $where, array $emit): array
    {
        $declared = array_map(static fn ($ref): string => $ref->command, $reaction['emits']);
        $named = array_map(strval(...), array_keys($emit));
        sort($declared, SORT_STRING);
        sort($named, SORT_STRING);
        if ($declared !== $named) {
            $this->fail('E6', '%s: emit keys are not exactly the emits commands', $where);
        }
        $out = [];
        foreach ($reaction['emits'] as $ref) {
            $target = $this->model->command($ref);
            if ($target === null) {
                $this->fail('E6', '%s: command "%s" does not exist', $where, $ref->command);
            }
            if ($target === null || !isset($emit[$ref->command])) {
                continue;
            }
            $value = $emit[$ref->command];
            $this->payload($value, $target[1], $event, $where);
            $out[] = ['aggregate' => $target[0], 'command' => $target[1], 'value' => $value];
        }

        return $out;
    }

    /**
     * A payload, `null` for no command, or `if` over both, at any depth (0006 section 1).
     *
     * @param Node $value
     */
    private function payload(array &$value, Command $command, ?Event $event, string $where): void
    {
        if ($value['t'] === 'null') {
            return;
        }
        if ($value['t'] === 'cond') {
            $this->bind($value['c'], $where . ': emit ' . $command->name, $event, 'E7', 'predicate');
            $this->payload($value['a'], $command, $event, $where);
            $this->payload($value['b'], $command, $event, $where);

            return;
        }
        if ($value['t'] !== 'ctx') {
            throw new FeelException('an emit value is a context, null, or "if c then ... else ..." of both');
        }
        $types = Type::scopeOf($command->data);
        foreach ($value['entries'] as $name => &$node) {
            if (!isset($types[$name])) {
                $this->fail('E6', '%s: "%s" is not a field of "%s"', $where, (string) $name, $command->name);
            }
            $this->bind($node, $where . ': ' . $command->name . '.' . $name, $event, 'E7', $types[$name] ?? 'value');
        }
        foreach ($command->data as $field) {
            if ($field->required && !$field->hasDefault && !isset($value['entries'][$field->name])) {
                $this->fail('E6', '%s: "%s" needs "%s"', $where, $command->name, $field->name);
            }
        }
    }

    /**
     * The names of a rule: the state, and the event where one triggers it.
     *
     * @param array<string, array<string, mixed>> $state
     * @return array<string, array<string, mixed>>
     */
    private static function scope(?Event $event, array $state): array
    {
        return ['state' => ['is' => 'object', 'of' => $state]] + ($event === null ? [] : ['event' => Type::objectOf($event->data)]);
    }

    /**
     * @param Node $node
     * @param string|array<string, mixed> $wanted
     */
    private function bind(array &$node, string $where, ?Event $event, string $code, string|array $wanted): void
    {
        foreach (Checker::check($node, self::scope($event, Type::scopeOf($this->manager->state)), $wanted) as $error) {
            // a name that is not there has its own code; what a rule gives belongs to the rule
            $this->fail($code === 'E5' && str_starts_with($error, 'unknown field') ? 'E7' : $code, '%s: %s', $where, $error);
        }
        $this->read[] = ['node' => $node, 'where' => $where, 'event' => $event];
    }

    /** @param list<Reaction> $reactions */
    private function neverSet(array $reactions): void
    {
        $types = Type::scopeOf($this->manager->state);
        $set = array_merge([$this->manager->correlationField => true], ...array_column($reactions, 'set'));
        foreach ($this->manager->state as $field) {
            if ($field->hasDefault || isset($set[$field->name])) {
                continue;
            }
            $places = [];
            foreach ($this->read as ['node' => $node, 'where' => $where, 'event' => $event]) {
                $valid = Checker::check($node, self::scope($event, $types)) === [];
                if ($valid && Checker::check($node, self::scope($event, array_diff_key($types, [$field->name => true]))) !== []) {
                    $places[$where] = true;
                }
            }
            foreach ($this->manager->timers as $timer) {
                if ($timer['at'] === $field->name) {
                    $places[sprintf('timer "%s"', $timer['name'])] = true;
                }
            }
            foreach (array_keys($places) as $where) {
                $this->fail('E10', '%s: no reaction sets "%s" and it has no default', (string) $where, $field->name);
            }
        }
    }

    /**
     * @param list<Event> $starts
     * @param list<Reaction> $reactions
     */
    private function warnings(array $starts, array $reactions): void
    {
        foreach ($starts as $start) {
            if (!in_array($start, array_column($reactions, 'event'), true)) {
                $this->warn('W1', 'start event %s has no reaction', $start->type);
            }
        }
        $armed = array_merge([], ...array_column($this->manager->reactions, 'setTimers'));
        $handled = array_column($this->manager->reactions, 'timer');
        foreach ($this->manager->timers as ['name' => $name]) {
            if (!in_array($name, $armed, true) || !in_array($name, $handled, true)) {
                $this->warn('W2', 'timer "%s" is never armed or never handled', $name);
            }
        }
        foreach (array_merge([], ...array_column($reactions, 'emits')) as ['aggregate' => $aggregate, 'command' => $command]) {
            // a repeated create meets its own stream, so the store refuses it
            if ($command->lifecycle === Lifecycle::Create) {
                continue;
            }
            if ($aggregate->stateMachine === null) {
                $this->warn('W3', '"%s" may apply twice: its aggregate has no state machine', $command->name);
            } elseif (self::admittedAgain($aggregate, $command)) {
                $this->warn('W3', '"%s" may apply twice: its own target state admits it again', $command->name);
            }
        }
        if (!$this->manager->state->has($this->manager->correlationField)) {
            $this->warn('W4', 'the state does not declare "%s"', $this->manager->correlationField);
        }
    }

    /** Whether the state a command leaves its aggregate in admits the command. */
    private static function admittedAgain(Aggregate $aggregate, Command $command): bool
    {
        $from = $states = $aggregate->stateMachine->admissibleFrom($command->name);
        foreach ($command->publishes as $event) {
            $to = $aggregate->stateMachine->transitionTarget($event);
            $states = $to === null ? $states : [$to];
        }

        return array_intersect($states, $from) !== [];
    }
}
