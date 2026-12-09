<?php

declare(strict_types=1);

namespace App\Shared\Process;

use App\Shared\EventStore\StoredEvent;
use App\Shared\Subscription\Causation;
use App\Shared\Values\Values;

/**
 * One step of a process manager's instance as a pure function of its record and the trigger (0006). A record is the
 * stored document: _id, state, position, retired, retiredAt, timers, nextDue, outbox, halted.
 *
 * @phpstan-type Event array{id: string, position: int, type: string, time: string, data: array<string, mixed>}
 * @phpstan-type Step array{doc: array<string, mixed>, commands: list<array<string, mixed>>, warnings: list<string>}
 */
final class Core
{
    /** The position of an instance that applied no event yet: below every store position. */
    public const NO_POSITION = -1;

    /** @return Event a feed event as a step and the inbox hold it */
    public static function event(StoredEvent $event): array
    {
        return ['id' => $event->id, 'position' => (int) $event->id, 'type' => $event->type, 'time' => self::stamp($event->time), 'data' => $event->payload];
    }

    /**
     * The instance an event of the feed belongs to; null for one without a correlation value, which belongs to none.
     *
     * @param array<string, mixed> $data
     */
    public static function key(ProcessDefinition $manager, array $data): ?string
    {
        $key = $data[$manager->correlationField()] ?? '';

        return $key === '' ? null : (is_scalar($key) ? (string) $key : (string) json_encode($key));
    }

    /** @return array<string, mixed> a new instance before its first step */
    public static function fresh(ProcessDefinition $manager, string $key): array
    {
        return [
            '_id' => $key, 'state' => $manager->initialState($key), 'position' => self::NO_POSITION, 'retired' => false, 'retiredAt' => null,
            'timers' => [], 'nextDue' => null, 'outbox' => [], 'halted' => null,
        ];
    }

    /**
     * A stored instance, read like a fresh one where an older release left a field out.
     *
     * @param array<string, mixed>|null $raw
     * @return array<string, mixed>|null
     */
    public static function stored(ProcessDefinition $manager, ?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        foreach (['state', 'timers', 'outbox'] as $field) {
            if (isset($raw[$field]) && !is_array($raw[$field])) {
                throw new \UnexpectedValueException(sprintf('the record of instance %s cannot be read: its %s is %s', $raw['_id'], $field, get_debug_type($raw[$field])));
            }
        }
        foreach ($raw['timers'] ?? [] as $name => $timer) {
            if (!is_string($timer['armingId'] ?? null) || !is_string($timer['due'] ?? null)) {
                throw new \UnexpectedValueException(sprintf('the record of instance %s cannot be read: its timer %s has no armingId and due', $raw['_id'], $name));
            }
        }
        $fresh = self::fresh($manager, (string) $raw['_id']);
        $doc = array_filter($raw, static fn (mixed $value): bool => $value !== null) + $fresh;
        $doc['state'] = ($raw['state'] ?? []) + $fresh['state'];
        $doc['nextDue'] = array_key_exists('nextDue', $raw) ? $raw['nextDue'] : self::nextDue($doc['timers']);
        $doc['halted'] = $doc['halted'] === false ? null : $doc['halted'];
        // a failure on its first event made this record: it has applied nothing, so it waits for a start
        $doc['retired'] = $doc['retired'] || ($raw['position'] ?? null) === self::NO_POSITION;

        return $doc;
    }

    /**
     * An event of the feed (0006 sections 3 and 4).
     *
     * @param array<string, mixed>|null $doc
     * @param Event $event
     * @return Step|null null when the instance ignores it
     */
    public static function onEvent(ProcessDefinition $manager, ?array $doc, array $event): ?array
    {
        $name = $manager->feedTypes()[$event['type']] ?? null;
        $key = self::key($manager, $event['data']);
        if ($name === null || $key === null || ($doc !== null && $doc['halted'] !== null)) {
            return null;
        }
        if ($doc !== null && !$doc['retired']) {
            if ($event['position'] <= $doc['position']) {
                return null;
            }
        } else {
            if (!$manager->startsWith($name) || ($doc !== null && $doc['retiredAt'] !== null && $event['position'] <= $doc['retiredAt'])) {
                return null;
            }
            $doc = self::fresh($manager, $key);
        }
        $step = self::react($manager, $doc, 'event:' . $name, $event['data'], $event['time'], (string) $event['position'], $event['position']);
        $step['doc']['position'] = $event['position'];

        return $step;
    }

    /**
     * The firing of one arming (0006 section 7).
     *
     * @param array<string, mixed>|null $doc
     * @return Step|null null for a firing that is no longer armed
     */
    public static function onTimer(ProcessDefinition $manager, ?array $doc, string $name, string $armingId): ?array
    {
        $timer = $doc['timers'][$name] ?? null;
        if ($doc === null || $doc['retired'] || $doc['halted'] !== null || $timer === null || $timer['armingId'] !== $armingId) {
            return null;
        }
        unset($doc['timers'][$name]);

        return self::react($manager, $doc, 'timer:' . $name, null, $timer['due'], $armingId, $doc['position']);
    }

    /**
     * Steps 1 to 6 of 0006 section 2.
     *
     * @param array<string, mixed> $doc
     * @param array<string, mixed>|null $event
     * @return Step
     */
    private static function react(ProcessDefinition $manager, array $doc, string $trigger, ?array $event, string $time, string $triggerId, int $retirePosition): array
    {
        $commands = $warnings = [];
        $reacts = $manager->reacts($trigger);
        $passes = !$reacts || $manager->condition($trigger, $doc['state'], $event);
        if ($reacts && $passes) {
            $doc['state'] = array_replace($doc['state'], $manager->set($trigger, $doc['state'], $event));
            foreach ($manager->cancelTimers($trigger) as $timer) {
                unset($doc['timers'][$timer]);
            }
            foreach ($manager->setTimers($trigger) as $timer) {
                $due = $manager->due($timer, $doc['state'], new \DateTimeImmutable($time));
                if ($due === null) {
                    unset($doc['timers'][$timer]);
                    $warnings[] = sprintf('timer %s not armed: its time is null', $timer);
                    continue;
                }
                $doc['timers'][$timer] = ['armingId' => self::armingId($manager->name(), (string) $doc['_id'], $timer, $triggerId), 'due' => self::stamp($due)];
            }
            foreach ($manager->emit($trigger, $doc['state'], $event) as $index => [$command, $payload]) {
                if ($payload !== null) {
                    $id = self::outboxId($manager->name(), (string) $doc['_id'], $triggerId, $index);
                    $commands[] = ['id' => $id, 'command' => $command, 'type' => $manager->commandTypes()[$command] ?? $command, 'data' => $payload];
                }
            }
        }
        if ($passes) {
            $doc['retired'] = $manager->ends($doc['state']);
            $doc['retiredAt'] = $doc['retired'] ? $retirePosition : $doc['retiredAt'];
            $doc['timers'] = $doc['retired'] ? [] : $doc['timers'];
        }
        $doc['nextDue'] = self::nextDue($doc['timers']);
        $doc['outbox'] = [...$doc['outbox'], ...$commands];

        return ['doc' => $doc, 'commands' => $commands, 'warnings' => $warnings];
    }

    /** The id of one outbox command, the same on every replay of its trigger; it is the command's causation. */
    public static function outboxId(string $manager, string $key, string $trigger, int $index): string
    {
        return $manager . ':' . $key . ':' . $trigger . ':' . $index;
    }

    /**
     * The id of one arming. The trigger is the position of the event or the arming id of the firing that armed it, so
     * a replay arms with the same id, and the event store knows the commands of a firing it has seen.
     */
    public static function armingId(string $manager, string $key, string $timer, string $trigger): string
    {
        return Causation::mintedId($manager . ':' . $key . ':' . $timer . ':' . $trigger);
    }

    /** A stored date-time of any form, or a day, as the instant of its timer; null when the value is neither. */
    public static function instant(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $time = Values::inUtc(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 ? $value . 'T00:00:00Z' : $value);

        return $time === null ? null : new \DateTimeImmutable($time);
    }

    /** @param array<string, array{armingId: string, due: string}> $timers */
    public static function nextDue(array $timers): ?string
    {
        $dues = array_column($timers, 'due');

        return $dues === [] ? null : min($dues);
    }

    /** UTC, fixed width, so due times compare as text in every store. */
    public static function stamp(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** The due time of a delay in UTC; a month that lacks the day gives its last one (0006 section 7). */
    public static function addTime(\DateTimeImmutable $from, int $value, string $unit): \DateTimeImmutable
    {
        $from = $from->setTimezone(new \DateTimeZone('UTC'));
        if ($unit !== 'months' && $unit !== 'years') {
            return $from->modify(sprintf('%+d %s', $value, $unit));
        }
        $month = $from->modify('first day of this month')->modify(sprintf('%+d %s', $value, $unit));

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min((int) $from->format('j'), (int) $month->format('t')));
    }
}
