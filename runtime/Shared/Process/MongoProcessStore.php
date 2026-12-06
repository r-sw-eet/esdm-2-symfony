<?php

declare(strict_types=1);

namespace App\Shared\Process;

use App\Shared\Subscription\Failure;
use MongoDB\Database;

/**
 * Instances as one document each in `pm_<manager>`, in the family's InstanceDoc shape (1001 M11): native
 * fields, `halted` null or the halt record, the events of a halted instance in `pm_<manager>_inbox`.
 */
class MongoProcessStore implements ProcessStore
{
    private const ARRAYS = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

    /** The position of an instance that applied no event yet: below every store position (EventSourcingDB starts at 0). */
    public const NO_POSITION = -1;

    /** A live instance: `halted` null, missing or false; any other value is a halt. */
    private const LIVE = ['$in' => [null, false]];

    public function __construct(private readonly Database $database)
    {
    }

    public static function collectionOf(string $manager): string
    {
        return 'pm_' . trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $manager))), '_');
    }

    public static function inboxOf(string $manager): string
    {
        return self::collectionOf($manager) . '_inbox';
    }

    public function setup(string $manager): void
    {
        $collection = $this->collection($manager);
        // every pass asks for a page of the owed and of the due instances, in the order these indexes keep
        $collection->createIndex(['halted' => 1, '_id' => 1]);
        $collection->createIndex(['nextDue' => 1]);
        $collection->createIndex(['parked' => 1], ['sparse' => true]);
        $this->inbox($manager)->createIndex(['instance' => 1, 'position' => 1]);
        // a record an older release kept as one JSON text takes the current shape, as does one lacking `nextDue`, so its timers fire (the tick selects by it)
        // and one an older release stored at 0 although it never applied event 0 reads -1 (see read)
        foreach ($collection->find(['$or' => [['doc' => ['$exists' => true]], ['nextDue' => ['$exists' => false]], ['position' => 0, '$or' => [['halted.event.id' => '0'], ['failingStep' => 'event:0'], ['parked' => true]]]]], self::ARRAYS) as $old) {
            $this->save($manager, $this->read($manager, (array) $old));
        }
        // instances an older generator kept in one shared collection move into the manager's own, once
        if ($collection->countDocuments([], ['limit' => 1]) === 0) {
            foreach ($this->database->selectCollection('process_instance')->find(['manager' => $manager]) as $old) {
                $instance = json_decode((string) $old['doc'], true);
                if (is_array($instance) && isset($instance['key'])) {
                    $this->save($manager, self::complete($instance));
                }
            }
        }
    }

    public function atomic(\Closure $work): mixed
    {
        return $work();
    }

    public function load(string $manager, string $key): ?array
    {
        $doc = $this->collection($manager)->findOne(['_id' => $key], self::ARRAYS);
        if ($doc === null) {
            return null;
        }
        $instance = $this->read($manager, (array) $doc);

        return $instance;
    }

    public function save(string $manager, array $instance): void
    {
        $key = (string) $instance['key'];
        $inbox = $instance['inbox'] ?? [];
        // the inbox is written before the record that points at it, so a crash between the two loses no event
        $positions = [];
        foreach ($inbox as $entry) {
            $positions[] = (int) $entry['position'];
            $this->inbox($manager)->replaceOne(['_id' => $key . ':' . $entry['position']], ['instance' => $key, 'position' => (int) $entry['position'], 'event' => $entry], ['upsert' => true]);
        }
        $doc = self::document($instance);
        $this->collection($manager)->replaceOne(['_id' => $key], $doc, ['upsert' => true]);
        // an applied event leaves the inbox only after the record that applied it is written
        if ($inbox !== [] || ($instance['parked'] ?? false)) {
            $this->inbox($manager)->deleteMany(['instance' => $key, 'position' => ['$nin' => $positions]]);
        }
    }

    public function counted(string $manager, string $key, string $step, string $counter, int $count, bool $halt, ?array $haltRecord, ?array $inboxEntry, ?array $fallbackDoc = null): bool
    {
        $previous = $count - 1;
        $guard = $counter === 'failures'
            ? ['outbox.0.id' => substr($step, 8)] + ($count === 1 ? [$counter => ['$exists' => false]] : [$counter => $previous])
            : ($count === 1
                ? ['$or' => [[$counter => ['$exists' => false]], ['failingStep' => ['$exists' => false]], ['failingStep' => ['$ne' => $step]]]]
                : [$counter => $previous, 'failingStep' => $step]);
        $filter = ['_id' => $key, 'halted' => self::LIVE] + $guard;
        $set = [$counter => $count, 'halted' => $halt ? $haltRecord : null];
        if ($counter === 'stepFailures') {
            $set['failingStep'] = $step;
        }
        if ($inboxEntry !== null) {
            $set['parked'] = true;
        }
        $update = ['$set' => $set];
        if ($fallbackDoc !== null) {
            // These fields are supplied by $set below; leaving them in the insert
            // document would make Mongo see two modifiers for the same path.
            $insert = self::document($fallbackDoc);
            unset($insert['halted'], $insert['failures'], $insert['stepFailures'], $insert['failingStep'], $insert['parked']);
            $update['$setOnInsert'] = $insert;
        }
        try {
            $result = $this->collection($manager)->updateOne($filter, $update, ['upsert' => true]);
        } catch (\MongoDB\Driver\Exception\BulkWriteException $e) {
            // A guarded upsert races an existing record: its duplicate key means the guard missed.
            if ($e->getCode() !== 11000) {
                throw $e;
            }
            return false;
        }
        if ($result->getMatchedCount() === 0 && $result->getUpsertedCount() === 0) {
            return false;
        }
        if ($inboxEntry !== null) {
            $this->inbox($manager)->replaceOne(['_id' => $key . ':' . $inboxEntry['position']], ['instance' => $key, 'position' => (int) $inboxEntry['position'], 'event' => $inboxEntry], ['upsert' => true]);
        }

        return true;
    }

    public function sent(string $manager, string $key, string $commandId): void
    {
        // one command leaves the outbox alone: no whole-record rewrite, so no lost update on it
        $this->collection($manager)->updateOne(
            ['_id' => $key, 'halted' => self::LIVE],
            // the count of a failed send names the outbox head: when that head leaves, the count goes
            // with it (the next head, if any, starts its own count)
            ['$pull' => ['outbox' => ['id' => $commandId]], '$unset' => ['failures' => '']]
        );
    }

    public function due(string $manager, string $now, int $limit): array
    {
        return $this->docs($manager, ['nextDue' => ['$ne' => null, '$lte' => $now], 'halted' => self::LIVE], ['nextDue' => 1], $limit);
    }

    public function nextDue(string $manager): ?string
    {
        $doc = $this->collection($manager)->findOne(['nextDue' => ['$ne' => null], 'halted' => self::LIVE], ['sort' => ['nextDue' => 1], 'projection' => ['nextDue' => 1]] + self::ARRAYS);

        return $doc === null ? null : (string) $doc['nextDue'];
    }

    public function pending(string $manager, int $limit, string $after): array
    {
        return $this->docs($manager, ['halted' => self::LIVE, 'outbox.0' => ['$exists' => true], '_id' => ['$gt' => $after]], ['_id' => 1], $limit);
    }

    public function replaying(string $manager, int $limit): array
    {
        return $this->docs($manager, ['parked' => true, 'halted' => self::LIVE], ['_id' => 1], $limit);
    }

    /**
     * An operator's repair of a halted instance: retry takes the failed step again, skip drops it (the
     * command it could not send, or the event it could not apply). The events it kept wait in its inbox.
     */
    public function retryInstance(string $manager, string $key): bool
    {
        return $this->repair($manager, $key, false);
    }

    public function skipInstance(string $manager, string $key): bool
    {
        return $this->repair($manager, $key, true);
    }

    private function repair(string $manager, string $key, bool $skip): bool
    {
        $instance = $this->load($manager, $key);
        if ($instance === null || !($instance['halted'] ?? false)) {
            return false;
        }
        $on = self::haltedOn($instance);
        if ($skip && $on['command'] !== null) {
            $instance['outbox'] = array_values(array_filter($instance['outbox'], static fn (array $c): bool => $c['id'] !== $on['command']['id']));
        } elseif ($skip && $on['event'] !== null && str_starts_with($on['event']['type'], 'timer')) {
            // the halted firing is dropped with its arming; left armed it would fire and halt again
            foreach ($instance['timers'] as $name => $timer) {
                if (($timer['armingId'] ?? null) === $on['event']['id'] && in_array($on['event']['type'], ['timer', 'timer:' . $name], true)) {
                    unset($instance['timers'][$name]);
                }
            }
        } elseif ($skip && $on['event'] !== null) {
            $position = (int) $on['event']['id'];
            $instance['inbox'] = array_values(array_filter($instance['inbox'] ?? [], static fn (array $e): bool => (int) $e['position'] !== $position));
            $instance['position'] = max((int) ($instance['position'] ?? -1), $position);
        }
        $instance['halted'] = false;
        unset($instance['haltedBy'], $instance['failures'], $instance['stepFailures']);
        $this->save($manager, $instance);

        return true;
    }

    /**
     * What a halted instance is stuck on: the outbox entry it could not send, or the event (or timer)
     * it could not apply. Exactly one of the two is set.
     *
     * @param array<string, mixed> $instance
     * @return array{command: array{id: string, type: string}|null, event: array{id: string, type: string}|null}
     */
    public static function haltedOn(array $instance): array
    {
        $by = (array) ($instance['haltedBy'] ?? []);
        $step = (string) ($by['step'] ?? '');
        if (isset($by['command']) || str_starts_with($step, 'command:')) {
            $id = (string) ($by['command'] ?? substr($step, 8));
            $entry = array_values(array_filter($instance['outbox'] ?? [], static fn (array $c): bool => $c['id'] === $id))[0] ?? null;

            return ['command' => ['id' => $id, 'type' => (string) ($entry['command'] ?? '')], 'event' => null];
        }
        if (str_starts_with($step, 'event:')) {
            $position = substr($step, 6);
            $entry = array_values(array_filter($instance['inbox'] ?? [], static fn (array $e): bool => (string) $e['position'] === $position))[0] ?? null;

            return ['command' => null, 'event' => ['id' => $position, 'type' => (string) ($entry['type'] ?? $by['event']['type'] ?? '')]];
        }
        if (str_starts_with($step, 'timer:')) {
            // `timer:<name>:<armingId>`; an older step held the arming alone
            $parts = explode(':', substr($step, 6), 2);

            return ['command' => null, 'event' => count($parts) === 2 ? ['id' => $parts[1], 'type' => 'timer:' . $parts[0]] : ['id' => $parts[0], 'type' => 'timer']];
        }
        // an older document that knew only that it halted: its head entry
        $head = $instance['outbox'][0] ?? null;

        return ['command' => $head === null ? null : ['id' => (string) $head['id'], 'type' => (string) $head['command']], 'event' => null];
    }

    /** @param int|null $cap at most this many, the first by instance id; null lists every one (`ops status`) */
    public function haltedInstances(string $manager, ?int $cap = self::HALTED_LIST_CAP): array
    {
        // an older document marks a halt with true or its error text, the current one with the halt record
        return $this->docs($manager, ['halted' => ['$nin' => [null, false]]], ['_id' => 1], $cap);
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, int> $sort
     * @return list<array<string, mixed>>
     */
    private function docs(string $manager, array $filter, array $sort, ?int $limit): array
    {
        $out = [];
        foreach ($this->collection($manager)->find($filter, ['sort' => $sort] + ($limit === null ? [] : ['limit' => $limit]) + self::ARRAYS) as $doc) {
            $out[] = $this->read($manager, (array) $doc);
        }

        return $out;
    }

    /**
     * The record in the InstanceDoc shape, from the runner's instance.
     *
     * @param array<string, mixed> $instance
     * @return array<string, mixed>
     */
    private static function document(array $instance): array
    {
        $halted = $instance['halted'] ?? false;
        $dues = array_column($instance['timers'], 'due');
        $failing = (array) ($instance['failures'] ?? []);
        $stepping = (array) ($instance['stepFailures'] ?? []);
        $head = $instance['outbox'][0]['id'] ?? null;
        $doc = [
            'state' => (object) $instance['state'],
            'position' => (int) $instance['position'],
            'retired' => (bool) $instance['retired'],
            'retiredAt' => $instance['retiredAt'],
            'timers' => (object) $instance['timers'],
            // the tick asks only for instances that are not halted
            'nextDue' => $dues === [] ? null : min($dues),
            'outbox' => array_map(static fn (array $c): array => ['id' => (string) $c['id'], 'command' => (string) $c['command'], 'type' => (string) ($c['type'] ?? $c['command']), 'data' => (object) ($c['payload'] ?? $c['data'] ?? [])], $instance['outbox']),
            'halted' => $halted ? self::haltRecord($instance) : null,
        ];
        if (($failing['step'] ?? null) === 'command:' . $head) {
            $doc['failures'] = (int) $failing['count'];
        }
        if (($stepping['step'] ?? '') !== '') {
            // the event or timer being applied; its step names which one, so another one starts at 1
            $doc['stepFailures'] = (int) $stepping['count'];
            $doc['failingStep'] = (string) $stepping['step'];
        }
        if (($instance['inbox'] ?? []) !== []) {
            $doc['parked'] = true;
        }

        return $doc;
    }

    /**
     * The halt record (error, command or event, attempts, since); an older halt without one keeps its shape.
     *
     * @param array<string, mixed> $instance
     */
    public static function haltRecord(array $instance): mixed
    {
        if (!isset($instance['haltedBy'])) {
            return $instance['halted'];
        }
        $by = (array) $instance['haltedBy'];
        $on = self::haltedOn($instance);
        $event = $on['event'];
        if ($event !== null && $event['type'] === 'timer') {
            foreach ($instance['timers'] as $name => $timer) {
                if (($timer['armingId'] ?? null) === $event['id']) {
                    $event['type'] = 'timer:' . $name;
                }
            }
        }

        return ['error' => (string) ($by['error'] ?? 'unknown'), 'command' => $on['command'], 'event' => $event, 'attempts' => (int) ($by['attempts'] ?? Failure::DETERMINISTIC_ATTEMPTS), 'since' => (string) ($by['since'] ?? Failure::now())];
    }

    /**
     * The runner's instance from a stored record: the InstanceDoc shape, or an older one (a JSON `doc`).
     *
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private function read(string $manager, array $doc): array
    {
        $key = (string) $doc['_id'];
        if (isset($doc['doc'])) {
            $instance = json_decode((string) $doc['doc'], true);

            return self::complete((is_array($instance) ? $instance : []) + ['key' => $key]);
        }
        $instance = ['key' => $key];
        foreach (['state', 'position', 'retired', 'retiredAt', 'timers'] as $field) {
            if (array_key_exists($field, $doc)) {
                $instance[$field] = $doc[$field];
            }
        }
        $instance['outbox'] = array_map(static fn (array $c): array => ['id' => (string) $c['id'], 'command' => (string) $c['command'], 'type' => (string) ($c['type'] ?? $c['command']), 'payload' => (array) ($c['data'] ?? $c['payload'] ?? [])], array_values((array) ($doc['outbox'] ?? [])));
        $halted = $doc['halted'] ?? null;
        if (is_array($halted)) {
            $instance['halted'] = true;
            $instance['haltedBy'] = ['step' => self::stepOf($halted), 'command' => $halted['command']['id'] ?? null, 'event' => $halted['event'] ?? null, 'error' => $halted['error'] ?? 'unknown', 'attempts' => $halted['attempts'] ?? Failure::DETERMINISTIC_ATTEMPTS, 'since' => $halted['since'] ?? Failure::now()];
        } elseif ($halted !== null && $halted !== false) {
            $instance['halted'] = $halted;
        }
        if (isset($doc['failures']) && $instance['outbox'] !== []) {
            $instance['failures'] = ['step' => 'command:' . $instance['outbox'][0]['id'], 'count' => (int) $doc['failures']];
        }
        if (isset($doc['stepFailures'], $doc['failingStep'])) {
            $instance['stepFailures'] = ['step' => (string) $doc['failingStep'], 'count' => (int) $doc['stepFailures']];
        }
        if ($doc['parked'] ?? false) {
            $instance['parked'] = true;
            $instance['inbox'] = [];
            foreach ($this->inbox($manager)->find(['instance' => $key], ['sort' => ['position' => 1]] + self::ARRAYS) as $entry) {
                $instance['inbox'][] = (array) $entry['event'];
            }
        }
        if (($instance['position'] ?? null) === 0 && self::waitsOnEventZero($instance)) {
            $instance['position'] = self::NO_POSITION;
        }

        return self::complete($instance);
    }

    /**
     * Whether an instance an older release stored at position 0 still has event 0 to apply: it failed
     * or halted on it, or keeps it in its inbox. Such a record never applied event 0.
     *
     * @param array<string, mixed> $instance
     */
    private static function waitsOnEventZero(array $instance): bool
    {
        return ($instance['stepFailures']['step'] ?? null) === 'event:0'
            || ($instance['haltedBy']['step'] ?? null) === 'event:0'
            || in_array(0, array_map('intval', array_column($instance['inbox'] ?? [], 'position')), true);
    }

    /** @param array<string, mixed> $halted a halt record */
    private static function stepOf(array $halted): string
    {
        if (isset($halted['command']['id'])) {
            return 'command:' . $halted['command']['id'];
        }
        $event = (array) ($halted['event'] ?? []);

        $type = (string) ($event['type'] ?? '');
        if (str_starts_with($type, 'timer:')) {
            return $type . ':' . ($event['id'] ?? '');
        }

        return $type === 'timer' ? 'timer:' . ($event['id'] ?? '') : 'event:' . ($event['id'] ?? '');
    }

    /**
     * A record an older generator wrote may lack fields: each reads as a new instance's.
     *
     * @param array<string, mixed> $instance
     * @return array<string, mixed>
     */
    private static function complete(array $instance): array
    {
        return $instance + [
            'state' => [], 'timers' => [], 'position' => self::NO_POSITION, 'retired' => false, 'retiredAt' => null,
            'outbox' => [], 'halted' => false, 'inbox' => [],
        ];
    }

    private function collection(string $manager): \MongoDB\Collection
    {
        return $this->database->selectCollection(self::collectionOf($manager));
    }

    private function inbox(string $manager): \MongoDB\Collection
    {
        return $this->database->selectCollection(self::inboxOf($manager));
    }
}
