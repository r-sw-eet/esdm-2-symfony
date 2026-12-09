<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

use Esdm\Generator\Adapter\Symfony\Types;
use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\Mapping;
use Esdm\Generator\Model\Command;
use Esdm\Generator\Model\Event;
use Esdm\Generator\Model\ProcessManager;
use Esdm\Generator\Rules\Processes as Rules;
use Esdm\Generator\Support\Str;

/**
 * Compiles a process manager (proposal 0006) into a `ProcessDefinition` class: its reactions as
 * PHP over `$state` and `$event`, its timers and its end conditions. Store and dispatch are the
 * runtime's and the target's.
 *
 * @phpstan-import-type Plan from Rules
 */
final class ProcessSpec
{
    public static function className(ProcessManager $pm): string
    {
        return Str::studly($pm->name) . 'Process';
    }

    /** @param Plan $plan */
    public static function classSource(string $namespace, array $plan): string
    {
        $pm = $plan['manager'];
        $types = array_map(self::ref(...), $plan['feed']);
        $starts = array_map(self::ref(...), $plan['starts']);
        $commandTypes = $conditions = $sets = $emits = $setTimers = $cancelTimers = $seen = [];
        foreach ($plan['reactions'] as $reaction) {
            $trigger = $reaction['event'] === null ? 'timer:' . $reaction['timer'] : 'event:' . self::ref($reaction['event']);
            $seen[$trigger] = true;
            if ($reaction['condition'] !== null) {
                $conditions[$trigger] = Feel::predicate($reaction['condition'], self::root(...));
            }
            if ($reaction['set'] !== []) {
                $values = [];
                foreach ($reaction['set'] as $property => $value) {
                    $values[] = var_export((string) $property, true) . ' => ' . Feel::compile($value, self::root(...));
                }
                $sets[$trigger] = '[' . implode(', ', $values) . ']';
            }
            $list = [];
            foreach ($reaction['emits'] as ['command' => $command, 'value' => $value]) {
                $type = $command->domain . '.' . $command->aggregate . '.' . $command->name;
                // a second command of the same name goes by its type
                $name = ($commandTypes[$command->name] ?? $type) === $type ? $command->name : $type;
                $commandTypes[$name] = $type;
                $list[] = '[' . var_export($name, true) . ', ' . self::payload($value, $command) . ']';
            }
            $emits[$trigger] = '[' . implode(', ', $list) . ']';
            $setTimers[$trigger] = $reaction['setTimers'];
            $cancelTimers[$trigger] = $reaction['cancelTimers'];
        }
        $ends = array_map(static fn (array $node): string => Feel::predicate($node, self::root(...)), $plan['ends']);

        $initial = [];
        foreach ($pm->state->fields as $field) {
            $initial[] = var_export($field->name, true) . ' => ' . ($field->name === $pm->correlationField ? '$key' : Types::defaultLiteral($field));
        }

        $dues = [];
        foreach ($pm->timers as $timer) {
            if ($timer['after'] !== null) {
                $dues[] = '            ' . var_export($timer['name'], true) . ' => Core::addTime($triggerTime, ' . (int) $timer['after']['value'] . ', ' . var_export($timer['after']['unit'], true) . '),';
            } elseif ($timer['at'] !== null) {
                $dues[] = '            ' . var_export($timer['name'], true) . ' => Core::instant($state[' . var_export($timer['at'], true) . '] ?? null),';
            }
        }

        $matchOf = static function (array $byTrigger, string $default): array {
            $lines = ['        return match ($trigger) {'];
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
            'use ' . explode('\\', $namespace)[0] . '\\Shared\\Feel\\Feel;',
            'use ' . explode('\\', $namespace)[0] . '\\Shared\\Process\\Core;',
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
            ...$matchOf($conditions, 'true'),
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
            '        return ' . ($ends === [] ? 'false' : implode(' || ', $ends)) . ';',
            '    }',
            '}',
            '',
        ];

        return implode("\n", $lines);
    }

    /** The two roots of a rule as the emitted class has them. */
    public static function root(string $name): string
    {
        return '$' . $name;
    }

    /**
     * What a command carries: a context, `null` for no command, or `if` over both, at any depth (0006 section 1).
     *
     * @param array<string, mixed> $node
     */
    private static function payload(array $node, Command $command): string
    {
        if ($node['t'] === 'null') {
            return 'null';
        }
        if ($node['t'] === 'cond') {
            return '(' . Feel::predicate($node['c'], self::root(...)) . ' ? ' . self::payload($node['a'], $command) . ' : ' . self::payload($node['b'], $command) . ')';
        }
        $parts = [];
        foreach ($node['entries'] as $name => $value) {
            $parts[] = Mapping::entry((string) $name, Feel::compile($value, self::root(...)), $command->data->field((string) $name));
        }

        return '[' . implode(', ', $parts) . ']';
    }

    private static function ref(Event $event): string
    {
        return $event->boundedContext . '/' . $event->aggregate . '/' . $event->name;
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
