<?php

declare(strict_types=1);

namespace App\Shared\Process;

use App\Shared\Subscription\Failure;
use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\ServerException;
use MongoDB\Operation\FindOneAndUpdate;

/** The records of one process manager, `pm_<name>`, and the events that wait behind a halt, `pm_<name>_inbox`. */
final class Instances
{
    /** /health lists at most this many halted instances per process manager, the first by instance id. */
    public const HALTED_LIST_CAP = 100;

    private const ARRAYS = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];
    private const LIVE = ['$in' => [null, false]];
    private const HALTED = ['$nin' => [null, false]];
    private const DUPLICATE_KEY = 11000;

    public function __construct(private readonly Database $database, public readonly string $manager)
    {
    }

    /** The indexes of the tick, and the records older releases kept in another shape. */
    public function setup(): void
    {
        $records = $this->records();
        $records->createIndex(['nextDue' => 1]);
        $records->createIndex(['halted' => 1, '_id' => 1]);
        $records->createIndex(['outbox.0' => 1], ['partialFilterExpression' => ['outbox.0' => ['$exists' => true]]]);
        $records->createIndex(['parked' => 1], ['partialFilterExpression' => ['parked' => true]]);
        $this->inbox()->createIndex(['instance' => 1, 'position' => 1]);
    }

    /** @return array<string, mixed>|null the record as it is stored */
    public function find(string $instance): ?array
    {
        return $this->records()->findOne(['_id' => $instance]);
    }

    /** @return array{halted: bool, parked: bool, owes: bool}|null what the lanes ask before a step, also of a record no step can read */
    public function outline(string $instance): ?array
    {
        $raw = $this->records()->findOne(['_id' => $instance], ['projection' => ['halted' => 1, 'parked' => 1, 'outbox.id' => 1]]);

        return $raw === null ? null : [
            'halted' => !in_array($raw['halted'] ?? null, [null, false], true),
            'parked' => ($raw['parked'] ?? false) === true,
            'owes' => ($raw['outbox'] ?? []) !== [],
        ];
    }

    /**
     * State, timers, position, retirement and outbox in one guarded write (0006 section 5). It only adds to the
     * outbox, and leaves counts, parking and halting to their own writes.
     *
     * @param array{doc: array<string, mixed>, commands: list<array<string, mixed>>} $step
     * @param array{position: int, timer?: string, armingId?: string} $guard
     * @return bool false on a guard miss: the caller reads again
     */
    public function commit(array $step, array $guard): bool
    {
        $doc = $step['doc'];
        $filter = ['_id' => $doc['_id'], 'halted' => self::LIVE];
        $update = ['$set' => [
            'state' => (object) $doc['state'],
            'retired' => $doc['retired'],
            'retiredAt' => $doc['retiredAt'],
            'timers' => (object) $doc['timers'],
            'nextDue' => $doc['nextDue'],
        ]];
        if ($step['commands'] !== []) {
            $update['$push'] = ['outbox' => ['$each' => array_map(static fn (array $c): array => ['data' => (object) $c['data']] + $c, $step['commands'])]];
        }
        $event = !isset($guard['timer']);
        if ($event) {
            $update['$set']['position'] = $doc['position'];
            $filter['$or'] = [['position' => ['$lt' => $guard['position']]], ['position' => null]];
            $update['$setOnInsert'] = ['halted' => null] + ($step['commands'] === [] ? ['outbox' => []] : []);
        } else {
            // a firing leaves the position alone: a record of an older release has none, and -1 would end it
            $filter['position'] = $guard['position'] === Core::NO_POSITION ? ['$in' => [Core::NO_POSITION, null]] : $guard['position'];
            $filter['timers.' . $guard['timer'] . '.armingId'] = $guard['armingId'] ?? '';
            // an event that waits comes before the timer
            $filter['parked'] = ['$ne' => true];
        }
        try {
            return self::write($this->records(), $filter, $update, $event);
        } catch (ServerException $e) {
            return $e->getCode() === self::DUPLICATE_KEY ? false : throw $e;
        }
    }

    /**
     * Writes data of an event or a command: an open value may have an empty key, which the driver refuses in an
     * update and not in this command.
     *
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $update
     * @return bool whether a document was written
     */
    private static function write(Collection $collection, array $filter, array $update, bool $upsert): bool
    {
        return $collection->findOneAndUpdate($filter, $update, ['upsert' => $upsert, 'projection' => ['_id' => 1], 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER]) !== null;
    }

    /**
     * Sets fields of an instance; a failure on its first event creates the record, so nothing of it is lost.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $fresh
     */
    public function strike(string $instance, array $fields, array $fresh): void
    {
        $this->records()->updateOne(['_id' => $instance], ['$set' => $fields, '$setOnInsert' => self::insert($fresh) + ['halted' => null]], ['upsert' => true]);
    }

    /** @return int the failures of a step counted so far; another step starts at none */
    public function failuresOf(string $instance, string $step): int
    {
        $doc = $this->records()->findOne(['_id' => $instance], ['projection' => ['failingStep' => 1, 'stepFailures' => 1]]);

        return ($doc['failingStep'] ?? null) === $step ? (int) ($doc['stepFailures'] ?? 0) : 0;
    }

    /** Clears the count of a step that went through; a count another step owns stays. */
    public function forgive(string $instance, string $step): void
    {
        $this->records()->updateOne(['_id' => $instance, 'failingStep' => $step], ['$unset' => ['stepFailures' => '', 'failingStep' => '']]);
    }

    /**
     * @param array{error: string, command: array{id: string, type: string}|null, event: array{id: string, type: string}|null, attempts: int} $halt
     * @param array<string, mixed> $fresh
     */
    public function haltProcess(string $instance, array $halt, array $fresh): void
    {
        try {
            $this->records()->updateOne(
                ['_id' => $instance, 'halted' => self::LIVE],
                ['$set' => ['halted' => $halt + ['since' => Failure::now()]], '$setOnInsert' => self::insert($fresh)],
                ['upsert' => true],
            );
        } catch (BulkWriteException $e) {
            // the instance is halted already: the first halt stays
            if ($e->getCode() !== self::DUPLICATE_KEY) {
                throw $e;
            }
        }
    }

    /**
     * The event before the mark that points at it, so a crash between the two loses none.
     *
     * @param array<string, mixed> $event
     */
    public function park(string $instance, array $event): void
    {
        self::write(
            $this->inbox(),
            ['_id' => $instance . ':' . $event['id']],
            ['$setOnInsert' => ['instance' => $instance, 'position' => $event['position'], 'event' => ['data' => (object) $event['data']] + $event]],
            true,
        );
        $this->records()->updateOne(['_id' => $instance], ['$set' => ['parked' => true]]);
    }

    /** @return array<string, array<string, mixed>> the first events of the inbox in feed order, by the id of their entry */
    public function parked(string $instance, int $limit): array
    {
        $events = [];
        foreach ($this->inbox()->find(['instance' => $instance], ['sort' => ['position' => 1], 'limit' => $limit]) as $entry) {
            // an older release left out the id, which is the position
            $events[(string) $entry['_id']] = (array) $entry['event'] + ['id' => (string) $entry['position']];
        }

        return $events;
    }

    public function unpark(string $entry): void
    {
        $this->inbox()->deleteOne(['_id' => $entry]);
    }

    public function inboxIsEmpty(string $instance): void
    {
        $this->records()->updateOne(['_id' => $instance], ['$unset' => ['parked' => '']]);
        // another worker may have parked an event since the read: the mark goes back, so the next tick drains it
        if ($this->waiting($instance) > 0) {
            $this->records()->updateOne(['_id' => $instance], ['$set' => ['parked' => true]]);
        }
    }

    /** One command leaves the outbox, with the count of its failures; also of an instance that halted meanwhile. */
    public function sent(string $instance, string $command): void
    {
        $this->records()->updateOne(['_id' => $instance], ['$pull' => ['outbox' => ['id' => $command]], '$unset' => ['failures' => '']]);
    }

    /** Records of an older release hold timers but no nextDue, which the tick selects on. */
    public function settleNextDue(ProcessDefinition $manager): void
    {
        foreach ($this->records()->find(['nextDue' => ['$exists' => false]]) as $raw) {
            try {
                $nextDue = Core::stored($manager, $raw)['nextDue'] ?? null;
            } catch (\Throwable) {
                // the tick takes it up at once and counts the failure on this instance
                $nextDue = Core::stamp(new \DateTimeImmutable());
            }
            $this->records()->updateOne(['_id' => $raw['_id'], 'nextDue' => ['$exists' => false]], ['$set' => ['nextDue' => $nextDue]]);
        }
    }

    /**
     * What there is to do now: instances with a timer due at `$until`, with commands owed (and which one is next) and
     * with events that wait; and when the next timer is due. Without `$until` no timer may fire yet, and `overdue` tells
     * whether one waits. An instance with events that wait fires nothing.
     *
     * @return array{due: list<string>, overdue: bool, until: ?string, owed: array<string, string>, parked: list<string>, nextDue: ?string}
     */
    public function scan(int $limit, string $owedAfter, ?string $until): array
    {
        $due = static fn (string $at): array => ['nextDue' => ['$ne' => null, '$lte' => $at], 'parked' => ['$ne' => true]];
        $ids = fn (array $filter, array $sort = ['_id' => 1]): array => array_map(
            static fn (array $d): string => (string) $d['_id'],
            iterator_to_array($this->records()->find($filter + ['halted' => self::LIVE], ['projection' => ['_id' => 1], 'sort' => $sort, 'limit' => $limit]), false),
        );
        $owed = [];
        $after = $owedAfter === '' ? [] : ['_id' => ['$gt' => $owedAfter]];
        foreach ($this->records()->find(['outbox.0' => ['$exists' => true], 'halted' => self::LIVE] + $after, ['projection' => ['outbox.id' => 1], 'sort' => ['_id' => 1], 'limit' => $limit]) as $doc) {
            $owed[(string) $doc['_id']] = (string) ($doc['outbox'][0]['id'] ?? '');
        }
        $now = Core::stamp(new \DateTimeImmutable());
        $next = $this->records()->findOne(['nextDue' => ['$gt' => $now], 'halted' => self::LIVE], ['projection' => ['nextDue' => 1], 'sort' => ['nextDue' => 1]]);

        return [
            'due' => $until === null ? [] : $ids($due($until), ['nextDue' => 1]),
            'overdue' => $until === null && $this->records()->findOne($due($now) + ['halted' => self::LIVE], ['projection' => ['_id' => 1]]) !== null,
            'until' => $until,
            'owed' => $owed,
            'parked' => $ids(['parked' => true]),
            'nextDue' => $next['nextDue'] ?? null,
        ];
    }

    // ---- halts, for /health and the repair CLI

    /** @return list<array<string, mixed>> the halted instances as /health lists them */
    public function haltedInstances(?int $cap = self::HALTED_LIST_CAP): array
    {
        $out = [];
        $options = ['projection' => ['halted' => 1, 'outbox' => ['$slice' => 1]], 'sort' => ['_id' => 1]] + ($cap === null ? [] : ['limit' => $cap]);
        foreach ($this->records()->find(['halted' => self::HALTED], $options) as $doc) {
            $halt = self::haltOf($doc);
            if ($halt !== null) {
                $out[] = ['id' => Failure::subscriptionId('pm', $this->manager), 'instance' => (string) $doc['_id'], 'command' => $halt['command']]
                    + ($halt['command'] === null && $halt['event'] !== null ? ['event' => $halt['event']] : [])
                    + ['error' => $halt['error'], 'attempts' => $halt['attempts'], 'since' => $halt['since']];
            }
        }

        return $out;
    }

    /**
     * The command or event it halted on is tried again, then the inbox drains.
     *
     * @return array{ok: true, command: ?array<string, mixed>, event: ?array<string, mixed>, inbox: int}|array{ok: false, code: string, message: string}
     */
    public function retryInstance(string $instance): array
    {
        return $this->repair($instance, null);
    }

    /**
     * That command leaves the outbox, or that event or firing is passed over.
     *
     * @return array{ok: true, command: ?array<string, mixed>, event: ?array<string, mixed>, inbox: int}|array{ok: false, code: string, message: string}
     */
    public function skipInstance(string $instance, string $on): array
    {
        return $this->repair($instance, $on);
    }

    /** @return array{ok: true, command: ?array<string, mixed>, event: ?array<string, mixed>, inbox: int}|array{ok: false, code: string, message: string} */
    private function repair(string $instance, ?string $skip): array
    {
        $doc = $this->find($instance);
        if ($doc === null) {
            return ['ok' => false, 'code' => 'UNKNOWN_INSTANCE', 'message' => sprintf('%s has no instance %s', $this->manager, $instance)];
        }
        $halt = self::haltOf($doc);
        $notHalted = ['ok' => false, 'code' => 'NOT_HALTED', 'message' => sprintf('instance %s of %s is not halted', $instance, $this->manager)];
        if ($halt === null) {
            return $notHalted;
        }
        $on = $halt['command']['id'] ?? $halt['event']['id'] ?? null;
        if ($skip !== null && $skip !== $on) {
            return ['ok' => false, 'code' => 'WRONG_EVENT', 'message' => sprintf('instance %s of %s is halted on %s, not on %s', $instance, $this->manager, $on ?? 'nothing', $skip)];
        }
        $update = ['$set' => ['halted' => null], '$unset' => ['failures' => '', 'stepFailures' => '', 'failingStep' => '']];
        if ($skip !== null && $halt['command'] !== null) {
            $update['$pull'] = ['outbox' => ['id' => $skip]];
        } elseif ($skip !== null) {
            $this->unpark($instance . ':' . $skip);
            $timers = is_array($doc['timers'] ?? null) ? $doc['timers'] : [];
            $timer = preg_replace('/^timer:/', '', (string) $halt['event']['type'], 1, $fired);
            // a halted firing is passed over by dropping its arming; left armed it would fire and halt again
            if ($fired === 1 && ($timers[$timer]['armingId'] ?? null) === $skip) {
                unset($timers[$timer]);
                $update['$set']['nextDue'] = Core::nextDue($timers);
                $update['$unset']['timers.' . $timer] = '';
            }
        }
        // only the halt that was read: another repair, or a new halt, is not lifted with it
        if ($this->records()->updateOne(['_id' => $instance, 'halted' => $doc['halted']], $update)->getMatchedCount() !== 1) {
            return $notHalted;
        }

        return ['ok' => true, 'command' => $halt['command'], 'event' => $halt['event'], 'inbox' => $this->waiting($instance)];
    }

    /**
     * A halt record; an older document that only says that it halted did so on its next command, after 3 failures.
     *
     * @param array<string, mixed> $doc
     * @return array{error: string, command: ?array<string, mixed>, event: ?array<string, mixed>, attempts: int, since: string}|null
     */
    private static function haltOf(array $doc): ?array
    {
        $halted = $doc['halted'] ?? null;
        if ($halted === null || $halted === false) {
            return null;
        }
        $head = $doc['outbox'][0] ?? null;
        $old = [
            'error' => is_string($halted) ? $halted : 'unknown',
            'command' => is_array($halted) || $head === null ? null : ['id' => $head['id'], 'type' => $head['command']],
            'event' => null, 'attempts' => Failure::DETERMINISTIC_ATTEMPTS, 'since' => Failure::now(),
        ];

        return is_array($halted) ? $halted + $old : $old;
    }

    private function waiting(string $instance): int
    {
        return $this->inbox()->countDocuments(['instance' => $instance]);
    }

    /**
     * @param array<string, mixed> $fresh
     * @return array<string, mixed>
     */
    private static function insert(array $fresh): array
    {
        unset($fresh['_id'], $fresh['halted']);

        return ['state' => (object) $fresh['state'], 'timers' => (object) $fresh['timers']] + $fresh;
    }

    private function records(): Collection
    {
        return $this->database->selectCollection('pm_' . Failure::snake($this->manager), self::ARRAYS);
    }

    private function inbox(): Collection
    {
        return $this->database->selectCollection('pm_' . Failure::snake($this->manager) . '_inbox', self::ARRAYS);
    }
}
