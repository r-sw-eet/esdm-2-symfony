<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\FeelException;
use Esdm\Generator\Model\Model;
use Esdm\Generator\Model\ProcessManager;
use Esdm\Generator\Support\Str;

/**
 * Compiles a process manager (proposal 0006) into a `ProcessDefinition` class: its reactions as
 * PHP over `$state` and `$event`, its timers and its end conditions. Store and dispatch are the
 * runtime's and the target's.
 */
final class ProcessSpec
{
    private const UNITS = ['seconds' => 'second', 'minutes' => 'minute', 'hours' => 'hour', 'days' => 'day', 'weeks' => 'week', 'months' => 'month', 'years' => 'year'];

    /** The process managers the generator compiles; prose ones are skipped (0006 §9). */
    public static function compiled(Model $model): array
    {
        return array_values(array_filter($model->processManagers, static fn (ProcessManager $pm): bool => $pm->feel));
    }

    public static function className(ProcessManager $pm): string
    {
        return Str::studly($pm->name) . 'Process';
    }

    /** @throws QuerySpecException on a rule of 0006's validation */
    public static function classSource(string $namespace, ProcessManager $pm, Model $model): string
    {
        if ($pm->deliveryGuarantee !== 'at-least-once' || $pm->idempotencyOwner !== 'self') {
            throw new QuerySpecException(sprintf('%s: v1 compiles at-least-once with idempotency owner self only', $pm->name), '0006-9');
        }
        $stateFields = array_map(static fn ($f): string => $f->name, $pm->state->fields);
        $types = [];
        $eventFields = [];
        $eventTypes = [];
        $commandTypes = [];
        foreach ($pm->feedEvents() as $ref) {
            $event = $model->aggregate($ref['boundedContext'], $ref['aggregate'])?->event($ref['event']);
            if ($event === null) {
                throw new QuerySpecException(sprintf('%s: %s/%s/%s is not an event of the model', $pm->name, $ref['boundedContext'], $ref['aggregate'], $ref['event']), '0006-E1');
            }
            if (!$event->data->has($pm->correlationField)) {
                throw new QuerySpecException(sprintf('%s: %s does not carry the correlation field %s', $pm->name, $ref['event'], $pm->correlationField), '0006-E1');
            }
            $types[$event->type] = self::ref($ref);
            $eventFields[self::ref($ref)] = array_map(static fn ($f): string => $f->name, $event->data->fields);
            foreach ($event->data->fields as $field) {
                $eventTypes[self::ref($ref)]['event.' . $field->name] = $field->jsonType;
            }
        }
        // operands are typed by their qualified path: state.<p> from the state, event.<p> from the handled event
        $stateTypes = [];
        foreach ($pm->state->fields as $field) {
            $stateTypes['state.' . $field->name] = $field->jsonType;
        }

        $starts = array_map(self::ref(...), $pm->startsWhen);
        $conditions = [];
        $sets = [];
        $emits = [];
        $setTimers = [];
        $cancelTimers = [];
        $seen = [];
        $uses = ['today' => false, 'now' => false];
        foreach ($pm->reactions as $reaction) {
            $trigger = $reaction['timer'] !== null ? 'timer:' . $reaction['timer'] : 'event:' . self::ref((array) $reaction['event']);
            if (isset($seen[$trigger])) {
                throw new QuerySpecException(sprintf('%s: two reactions for %s', $pm->name, $trigger), '0006-E4');
            }
            $seen[$trigger] = true;
            foreach ([...$reaction['setTimers'], ...$reaction['cancelTimers'], ...($reaction['timer'] !== null ? [$reaction['timer']] : [])] as $timer) {
                if ($pm->timer($timer) === null) {
                    throw new QuerySpecException(sprintf('%s: the timer %s is not declared', $pm->name, $timer), '0006-E2');
                }
            }
            $fields = $reaction['timer'] !== null ? null : ($eventFields[substr($trigger, 6)] ?? []);
            $bind = self::binder($pm, $stateFields, $fields);
            try {
                $rule = Feel::parse($reaction['rule']);
            } catch (FeelException $e) {
                throw new QuerySpecException(sprintf('%s: rule of %s: %s', $pm->name, $trigger, $e->getMessage()), '0006-E5');
            }
            if (($rule['t'] ?? '') !== 'ctx') {
                throw new QuerySpecException(sprintf('%s: the rule of %s is not a FEEL context', $pm->name, $trigger), '0006-E5');
            }
            foreach (array_keys($rule['entries']) as $entry) {
                if (!in_array($entry, ['condition', 'set', 'emit'], true)) {
                    throw new QuerySpecException(sprintf('%s: %s has the entry %s', $pm->name, $trigger, $entry), '0006-E5');
                }
            }
            try {
                foreach (Feel::arithmeticErrors($rule, $stateTypes + ($reaction['timer'] !== null ? [] : ($eventTypes[substr($trigger, 6)] ?? []))) as $error) {
                    throw new FeelException($error);
                }
                if (isset($rule['entries']['condition'])) {
                    $conditions[$trigger] = self::compile($rule['entries']['condition'], $bind, $uses);
                }
                if (isset($rule['entries']['set'])) {
                    $set = $rule['entries']['set'];
                    if (($set['t'] ?? '') !== 'ctx') {
                        throw new FeelException('set is a context of state properties');
                    }
                    foreach (array_keys($set['entries']) as $property) {
                        if (!in_array($property, $stateFields, true)) {
                            throw new FeelException(sprintf('set names %s, which the state does not declare', $property));
                        }
                    }
                    $sets[$trigger] = self::compile($set, $bind, $uses);
                }
                $declared = array_map(static fn (array $e): string => $e['command'], $reaction['emits']);
                $emit = $rule['entries']['emit'] ?? null;
                $keys = $emit !== null && ($emit['t'] ?? '') === 'ctx' ? array_keys($emit['entries']) : [];
                if ($emit !== null && ($emit['t'] ?? '') !== 'ctx' || $keys !== $declared && array_diff($declared, $keys) !== [] || array_diff($keys, $declared) !== []) {
                    throw new QuerySpecException(sprintf('%s: the emit keys of %s are not exactly its emits', $pm->name, $trigger), '0006-E6');
                }
                $list = [];
                foreach ($reaction['emits'] as $target) {
                    $command = self::command($model, $target);
                    $commandTypes[$target['command']] = $command->domain . '.' . $command->aggregate . '.' . $command->name;
                    $value = $emit['entries'][$target['command']] ?? ['t' => 'null'];
                    if (($value['t'] ?? '') === 'ctx') {
                        $commandFields = array_map(static fn ($f): string => $f->name, $command->data->fields);
                        foreach (array_keys($value['entries']) as $field) {
                            if (!in_array($field, $commandFields, true)) {
                                throw new QuerySpecException(sprintf('%s: %s is not a field of %s', $pm->name, $field, $target['command']), '0006-E6');
                            }
                        }
                        foreach ($command->data->fields as $field) {
                            if ($field->required && !isset($value['entries'][$field->name])) {
                                throw new QuerySpecException(sprintf('%s: the emit of %s misses the required %s', $pm->name, $target['command'], $field->name), '0006-E6');
                            }
                        }
                    }
                    $list[] = '[' . var_export($target['command'], true) . ', ' . self::compile($value, $bind, $uses) . ']';
                }
                $emits[$trigger] = '[' . implode(', ', $list) . ']';
            } catch (FeelException $e) {
                throw new QuerySpecException(sprintf('%s: rule of %s: %s', $pm->name, $trigger, $e->getMessage()), '0006-E7');
            }
            $setTimers[$trigger] = $reaction['setTimers'];
            $cancelTimers[$trigger] = $reaction['cancelTimers'];
        }

        $ends = [];
        $bindState = self::binder($pm, $stateFields, null);
        foreach ($pm->endsWhen as $end) {
            try {
                $ast = Feel::parse($end['condition']);
                // the same arithmetic gate as an admit guard, over the declared state types (0002 amendment)
                foreach (Feel::arithmeticErrors($ast, $stateTypes) as $error) {
                    throw new FeelException($error);
                }
                $ends[] = self::compile($ast, $bindState, $uses);
            } catch (FeelException $e) {
                throw new QuerySpecException(sprintf('%s: endsWhen %s: %s', $pm->name, $end['name'], $e->getMessage()), '0006-E8');
            }
        }

        $initial = [];
        foreach ($pm->state->fields as $field) {
            $initial[] = var_export($field->name, true) . ' => ' . ($field->name === $pm->correlationField ? '$key' : ($field->hasDefault ? var_export($field->default, true) : 'null'));
        }

        $dues = [];
        foreach ($pm->timers as $timer) {
            if ($timer['after'] !== null) {
                $unit = self::UNITS[$timer['after']['unit']] ?? null;
                if ($unit === null) {
                    throw new QuerySpecException(sprintf('%s: unknown unit %s', $pm->name, $timer['after']['unit']), '0006-E3');
                }
                $dues[] = '            ' . var_export($timer['name'], true) . ' => $triggerTime->modify(' . var_export('+' . $timer['after']['value'] . ' ' . $unit, true) . '),';
            } elseif ($timer['at'] !== null) {
                $dues[] = '            ' . var_export($timer['name'], true) . ' => isset($state[' . var_export($timer['at'], true) . ']) ? new \\DateTimeImmutable((string) $state[' . var_export($timer['at'], true) . ']) : null,';
            }
        }

        $clock = [];
        if ($uses['today']) {
            $clock[] = "        \$today = gmdate('Y-m-d');";
        }
        if ($uses['now']) {
            $clock[] = "        \$now = gmdate('Y-m-d\\\\TH:i:s\\\\Z');";
        }
        $matchOf = static function (array $byTrigger, string $default) use ($clock): array {
            $lines = $clock;
            $lines[] = '        return match ($trigger) {';
            foreach ($byTrigger as $trigger => $php) {
                $lines[] = '            ' . var_export($trigger, true) . ' => ' . $php . ',';
            }
            $lines[] = '            default => ' . $default . ',';
            $lines[] = '        };';

            return $lines;
        };
        $listOf = static fn (array $byTrigger): array => array_map(
            static fn (array $l): string => '[' . implode(', ', array_map(static fn (string $t): string => var_export($t, true), $l)) . ']',
            $byTrigger,
        );

        $class = self::className($pm);
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            'namespace ' . $namespace . ';',
            '',
            'use ' . explode('\\', $namespace)[0] . '\\Shared\\Process\\ProcessDefinition;',
            '',
            '/** Process manager `' . $pm->name . '` (proposal 0006), compiled from its FEEL rules. */',
            'final class ' . $class . ' implements ProcessDefinition',
            '{',
            '    public function name(): string',
            '    {',
            '        return ' . var_export($pm->name, true) . ';',
            '    }',
            '',
            '    public function feedTypes(): array',
            '    {',
            '        return ' . self::map($types) . ';',
            '    }',
            '',
            '    public function commandTypes(): array',
            '    {',
            '        return ' . self::map($commandTypes) . ';',
            '    }',
            '',
            '    public function startsWith(string $event): bool',
            '    {',
            '        return in_array($event, ' . self::map($starts) . ', true);',
            '    }',
            '',
            '    public function correlationField(): string',
            '    {',
            '        return ' . var_export(Str::camel($pm->correlationField), true) . ';',
            '    }',
            '',
            '    public function initialState(string $key): array',
            '    {',
            '        return [' . implode(', ', $initial) . '];',
            '    }',
            '',
            '    public function reacts(string $trigger): bool',
            '    {',
            '        return in_array($trigger, ' . self::map(array_keys($seen)) . ', true);',
            '    }',
            '',
            '    public function condition(string $trigger, array $state, ?array $event): bool',
            '    {',
            ...$matchOf(array_map(static fn (string $c): string => '(bool) (' . $c . ')', $conditions), 'true'),
            '    }',
            '',
            '    public function set(string $trigger, array $state, ?array $event): array',
            '    {',
            ...$matchOf($sets, '[]'),
            '    }',
            '',
            '    public function cancelTimers(string $trigger): array',
            '    {',
            ...$matchOf(array_filter($listOf($cancelTimers), static fn (string $l): bool => $l !== '[]'), '[]'),
            '    }',
            '',
            '    public function setTimers(string $trigger): array',
            '    {',
            ...$matchOf(array_filter($listOf($setTimers), static fn (string $l): bool => $l !== '[]'), '[]'),
            '    }',
            '',
            '    public function due(string $timer, array $state, \\DateTimeImmutable $triggerTime): ?\\DateTimeImmutable',
            '    {',
            '        return match ($timer) {',
            ...$dues,
            '            default => null,',
            '        };',
            '    }',
            '',
            '    public function emit(string $trigger, array $state, ?array $event): array',
            '    {',
            ...$matchOf($emits, '[]'),
            '    }',
            '',
            '    public function ends(array $state): bool',
            '    {',
            ...$clock,
            '        return ' . ($ends === [] ? 'false' : implode(' || ', array_map(static fn (string $e): string => '(bool) (' . $e . ')', $ends))) . ';',
            '    }',
            '}',
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * The commands any process manager emits, for the target's command bus.
     *
     * @return list<array{boundedContext: string, aggregate: string, command: string}>
     */
    public static function emittedCommands(Model $model): array
    {
        $out = [];
        foreach (self::compiled($model) as $pm) {
            foreach ($pm->reactions as $reaction) {
                foreach ($reaction['emits'] as $emit) {
                    $out[$emit['boundedContext'] . '/' . $emit['aggregate'] . '/' . $emit['command']] = $emit;
                }
            }
        }

        return array_values($out);
    }

    /** @param array{boundedContext: string, aggregate: string, command: string} $target */
    private static function command(Model $model, array $target): \Esdm\Generator\Model\Command
    {
        foreach ($model->aggregate($target['boundedContext'], $target['aggregate'])?->commands ?? [] as $command) {
            if ($command->name === $target['command']) {
                return $command;
            }
        }

        throw new QuerySpecException(sprintf('%s/%s/%s is not a command of the model', $target['boundedContext'], $target['aggregate'], $target['command']), '0006-E6');
    }

    /**
     * `state.x` and `event.x` are the only roots; `event` is unbound in a timer reaction and in endsWhen.
     *
     * @param list<string> $stateFields
     * @param list<string>|null $eventFields null when `event` is not bound
     */
    private static function binder(ProcessManager $pm, array $stateFields, ?array $eventFields): \Closure
    {
        return static function (array $node) use ($pm, $stateFields, $eventFields): void {
            if (($node['t'] ?? '') === 'id' && !in_array($node['name'], ['state', 'event'], true)) {
                throw new FeelException(sprintf('"%s" is not a root: write state.%1$s or event.%1$s', $node['name']));
            }
            if (($node['t'] ?? '') !== 'path' || ($node['target']['t'] ?? '') !== 'id') {
                return;
            }
            $root = $node['target']['name'];
            $property = (string) $node['property'];
            if ($root === 'state' && !in_array($property, $stateFields, true)) {
                throw new FeelException(sprintf('state.%s: the state of %s does not declare it', $property, $pm->name));
            }
            if ($root === 'event' && ($eventFields === null || !in_array($property, $eventFields, true))) {
                throw new FeelException($eventFields === null ? 'event is not bound here' : sprintf('event.%s: the trigger event does not carry it', $property));
            }
        };
    }

    /**
     * @param array<string, mixed> $ast
     * @param array{today: bool, now: bool} $uses
     */
    private static function compile(array $ast, \Closure $bind, array &$uses): string
    {
        self::walk($ast, $bind);
        $compiled = Feel::compile($ast, static fn (string $name): string => '$' . $name);
        $uses['today'] = $uses['today'] || $compiled['usesToday'];
        $uses['now'] = $uses['now'] || $compiled['usesNow'];

        return $compiled['php'];
    }

    /** @param array<string, mixed> $node */
    private static function walk(array $node, \Closure $visit): void
    {
        $visit($node);
        if (($node['t'] ?? '') === 'path') {
            if (($node['target']['t'] ?? '') !== 'id') {
                self::walk($node['target'], $visit);
            }

            return;
        }
        foreach ($node as $key => $child) {
            if ($key === 'entries' || $key === 'args' || $key === 'list') {
                foreach ((array) $child as $item) {
                    if (is_array($item)) {
                        self::walk($item, $visit);
                    }
                }
            } elseif (is_array($child) && isset($child['t'])) {
                self::walk($child, $visit);
            }
        }
    }

    /** @param array{boundedContext: string, aggregate: string, event: string} $ref */
    private static function ref(array $ref): string
    {
        return $ref['boundedContext'] . '/' . $ref['aggregate'] . '/' . $ref['event'];
    }

    /** @param array<int|string, string> $map */
    private static function map(array $map): string
    {
        $parts = [];
        foreach ($map as $k => $v) {
            $parts[] = (array_is_list($map) ? '' : var_export($k, true) . ' => ') . var_export($v, true);
        }

        return '[' . implode(', ', $parts) . ']';
    }
}
