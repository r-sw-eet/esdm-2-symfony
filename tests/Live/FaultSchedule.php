<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Live;

/** The schedule of the process manager fault tests, drawn from a seed as every generator of the family draws it. */
final class FaultSchedule
{
    private const EVENTS = ['opened', 'opened-due', 'renewed', 'renewed-due', 'renewed-due', 'held', 'reminded', 'overdue', 'overdue', 'returned'];
    private const FAULTS = ['none', 'again', 'older', 'rival', 'kill', 'lost-send', 'lost-answer', 'halt'];

    /** Defines `$pureRun`: a schedule without its faults through the pure steps of the app. */
    public const PURE_RUN = <<<'PHP'
    use App\Shared\Process\Core;
    $pureRun = static function ($def, array $steps): array {
        $records = $sent = $skipped = [];
        foreach ($steps as ['step' => $step, 'event' => $event]) {
            $doc = $records[$step['instance']] ?? null;
            $doc = Core::onEvent($def, $doc, $event)['doc'] ?? $doc;
            while ($doc !== null) {
                if ($doc['outbox'] !== []) {
                    $command = array_shift($doc['outbox']);
                    if (($step['repair'] ?? null) === 'skip') {
                        $skipped[] = $command['id'];
                    } else {
                        $sent[] = $command;
                    }
                    continue;
                }
                $due = array_filter($doc['timers'], static fn (array $t): bool => strtotime($t['due']) <= time());
                if ($due === []) {
                    break;
                }
                $name = array_key_first($due);
                $doc = Core::onTimer($def, $doc, $name, $due[$name]['armingId'])['doc'];
            }
            if ($doc !== null) {
                $records[$step['instance']] = $doc;
            }
        }
        ksort($records);
        return ['steps' => array_column($steps, 'step'), 'sent' => $sent, 'skipped' => $skipped, 'records' => array_values($records)];
    };

    PHP;

    /** @return list<array{event: string, instance: string, at: int, fault: string, after?: int, repair?: string}> */
    public static function of(int $seed): array
    {
        $x = $seed;
        $pick = static function (int $n) use (&$x): int {
            $x = ($x * 48271) % 2147483647;

            return $x % $n;
        };
        for ($i = 0; $i < 10; $i++) {
            $pick(1);
        }
        $steps = [];
        for ($at = 1; $at <= 16; $at++) {
            $instance = ['i1', 'i2'][$pick(2)];
            $event = self::EVENTS[$pick(10)];
            $fault = self::FAULTS[$pick(8)];
            $k = $pick(10);
            $steps[] = ['event' => $event, 'instance' => $instance, 'at' => $at, 'fault' => $fault]
                + ($fault === 'kill' ? ['after' => $k % 5] : [])
                + ($fault === 'halt' ? ['repair' => $k % 2 === 0 ? 'retry' : 'skip'] : []);
        }

        return $steps;
    }

    /**
     * @param array<string, array{type: string, data: array<string, mixed>}> $events
     * @return array{id: string, position: int, type: string, time: string, data: array<string, mixed>}
     */
    public static function event(array $events, string $name, string $instance, int $at): array
    {
        return ['id' => (string) $at, 'position' => $at, 'type' => $events[$name]['type'], 'time' => sprintf('2026-01-01T00:00:%02d.000Z', $at), 'data' => ['id' => $instance] + ($events[$name]['data'] ?? [])];
    }
}
