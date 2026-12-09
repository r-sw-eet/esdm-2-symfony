<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Ops\Telemetry;
use App\Shared\ConcurrencyViolation;
use App\Shared\Errors;
use App\Shared\MalformedSubject;
use App\Shared\SubjectNotPristine;
use App\Shared\Subscription\Feed;
use App\Shared\Subscription\StoreFailure;

/**
 * The event store port on EventSourcingDB (1001 M1): appends the decider's events under a subject with
 * a write precondition and replays subjects for command handling. The wire format matches the nimbus
 * codegens: data = { payload, nimbusMeta: { correlationid, causationid } }.
 *
 * @phpstan-import-type Clause from BoundaryCondition
 */
final class EventStore
{
    public const PRISTINE = 'pristine';
    public const POPULATED = 'populated';

    /** Whether `ops verify` has a chain to check: this store keeps its own. */
    public const HAS_CHAIN = false;

    public function __construct(private readonly StoreConnection $connection, private readonly string $source)
    {
    }

    /**
     * @param list<DomainEvent> $events
     * @param BoundaryCondition|null $condition the 0007 instances that must not have moved since the decision read them
     * @param string|null $onEventId the subject's last event when the decision read it: the write refuses a moved subject
     * @param string|null $causation what a reaction's command was caused by; stored with its events, so the command is known when it comes again
     */
    public function append(string $subject, array $events, string $correlationId, ?string $precondition = null, ?BoundaryCondition $condition = null, ?string $onEventId = null, ?string $causation = null): void
    {
        $meta = ['correlationid' => $correlationId] + ($causation === null ? [] : ['causationid' => $causation]);
        $candidates = array_map(fn (DomainEvent $event): array => [
            'source' => $this->source,
            'subject' => $subject,
            'type' => $event->type,
            'data' => ['payload' => $event->data === [] ? new \stdClass() : $event->data, 'nimbusMeta' => $meta],
        ], $events);
        $preconditions = match (true) {
            $onEventId !== null => [self::precondition('isSubjectOnEventId', ['subject' => $subject, 'eventId' => $onEventId])],
            $precondition === self::PRISTINE => [self::precondition('isSubjectPristine', ['subject' => $subject])],
            $precondition === self::POPULATED => [self::precondition('isSubjectPopulated', ['subject' => $subject])],
            default => [],
        };
        if ($condition !== null) {
            $preconditions[] = self::precondition('isEventQlQueryTrue', ['query' => 'FROM e IN events WHERE e.id AS INT > ' . $condition->position . ' AND (' . self::selector($condition->clauses) . ') PROJECT INTO COUNT() == 0']);
        }

        try {
            $serialized = array_map(static fn (array $c): string => json_encode($c, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $candidates);
            Telemetry::write('eventsourcingdb', $serialized, fn () => $this->connection->write('/api/v2/data/write-events', ['events' => $candidates, 'preconditions' => $preconditions]));
        } catch (StoreFailure $e) {
            if (self::refusesSubject($e)) {
                throw new MalformedSubject($subject, $e);
            }
            if (self::refusesSize($e)) {
                throw Errors::eventTooLarge($e);
            }
            if ($e->state !== StoreConnection::PRECONDITION_VIOLATED) {
                throw $e;
            }
            // of several preconditions the pristine one failed if its subject has events
            if ($precondition === self::PRISTINE && $onEventId === null && $this->hasEvents($subject)) {
                throw new SubjectNotPristine($subject, $e);
            }

            throw ConcurrencyViolation::broken($subject, $e->getMessage(), $e);
        }
    }

    /**
     * @param array<string, string> $payload
     * @return array{type: string, payload: array<string, string>}
     */
    private static function precondition(string $type, array $payload): array
    {
        return ['type' => $type, 'payload' => $payload];
    }

    /** Whether the subject holds events of the command this causation sent. */
    public function causedBy(string $subject, string $causation): bool
    {
        foreach ($this->load($subject) as $event) {
            if ($event->causationId === $causation) {
                return true;
            }
        }

        return false;
    }

    public function hasEvents(string $subject): bool
    {
        foreach ($this->load($subject) as $event) {
            return true;
        }

        return false;
    }

    /** The store's refusal of a subject it cannot hold; any other failure stays an error. */
    private static function refusesSubject(StoreFailure $e): bool
    {
        return $e->state === 'subject-malformed';
    }

    /** The store's refusal of an event for its size, or of a request whose keys make it too long. */
    private static function refusesSize(StoreFailure $e): bool
    {
        return in_array($e->state, ['413', 'event-too-large', 'query-too-long'], true);
    }

    /** The id of the newest event in the store, or -1 when it is empty. */
    public function head(): int
    {
        foreach ($this->read('/', ['recursive' => true, 'order' => 'antichronological']) as $event) {
            return (int) $event['id'];
        }

        return -1;
    }

    /**
     * The stored events of 0007 boundary instances, oldest first.
     *
     * @param list<Clause> $clauses
     * @return list<StoredEvent>
     */
    public function query(array $clauses): array
    {
        $query = 'FROM e IN events WHERE ' . self::selector($clauses) . ' PROJECT INTO e';
        try {
            $rows = iterator_to_array($this->connection->read('/api/v2/data/run-eventql-query', ['query' => $query], 'row'), false);
        } catch (StoreFailure $e) {
            throw self::refusesSize($e) ? Errors::eventTooLarge($e) : $e;
        }
        usort($rows, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

        return array_map(StoredEvent::fromArray(...), $rows);
    }

    /**
     * The events of the clauses as an EventQL condition over `e`.
     *
     * @param list<Clause> $clauses
     */
    private static function selector(array $clauses): string
    {
        $any = [];
        foreach ($clauses as ['type' => $type, 'data' => $data]) {
            $all = ['e.type == ' . self::literal($type)];
            foreach ($data as $field => $value) {
                $all[] = 'e.data.payload.' . $field . ' == ' . self::literal($value);
            }
            $any[] = '(' . implode(' AND ', $all) . ')';
        }

        return implode(' OR ', $any);
    }

    /** EventQL knows the escapes of these four characters alone and takes every other one as it is, so this is not JSON. */
    private static function literal(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => json_encode($value, JSON_THROW_ON_ERROR),
            is_string($value) => '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r']) . '"',
            default => throw new \InvalidArgumentException('a boundary key is a text, a number or a boolean'),
        };
    }

    /** @return \Generator<int, StoredEvent> */
    public function load(string $subject): \Generator
    {
        try {
            foreach ($this->read($subject, ['recursive' => false]) as $event) {
                yield StoredEvent::fromArray($event);
            }
        } catch (StoreFailure $e) {
            throw self::refusesSubject($e) ? new MalformedSubject($subject, $e) : $e;
        }
    }

    /**
     * The events after a position under a subject, oldest first, out of the next $limit of the log.
     *
     * @return list<array<string, mixed>> CloudEvents in the shape the stream hands over
     */
    public function after(int $position, int $limit, string $root = '/'): array
    {
        // event ids are dense from 0, so the upper bound ends the read after one page of the log
        $bounds = ['upperBound' => ['id' => (string) ($position + $limit), 'type' => 'inclusive']]
            + ($position < 0 ? [] : ['lowerBound' => ['id' => (string) $position, 'type' => 'exclusive']]);

        $events = [];
        $bytes = 0;
        foreach ($this->read($root, ['recursive' => true] + $bounds) as $event) {
            $events[] = $event;
            $bytes += $event['bytes'];
            if ($bytes >= Feed::PAGE_BYTES) {
                break;
            }
        }

        return $events;
    }

    /** A page tells nothing of the newest event here; a restored store ends the stream. */
    public function pageHead(): ?int
    {
        return null;
    }

    public function newest(): int
    {
        return $this->head();
    }

    /**
     * @param list<string> $ids
     * @return array<string, string> the hashes of the events that are there, by id
     */
    public function hashes(array $ids): array
    {
        $hashes = [];
        foreach ($ids as $id) {
            $bound = ['id' => $id, 'type' => 'inclusive'];
            foreach ($this->read('/', ['recursive' => true, 'lowerBound' => $bound, 'upperBound' => $bound]) as $event) {
                if ((string) $event['id'] === $id) {
                    $hashes[$id] = (string) ($event['hash'] ?? '');
                }
            }
        }

        return $hashes;
    }

    /**
     * @param array<string, mixed> $options
     * @return \Generator<int, array<string, mixed>>
     */
    private function read(string $subject, array $options): \Generator
    {
        return $this->connection->read('/api/v2/data/read-events', ['subject' => $subject, 'options' => $options], 'event');
    }

    /** A real authenticated call: a refused token, or an answer that is not the store's, is a configuration error the role exits on (D4). */
    public function probe(): void
    {
        $this->connection->verify();
    }

    public function verify(): never
    {
        throw new \LogicException('EventSourcingDB keeps its own chain');
    }

    /** Where a cursor stood under an older generator: this store kept none of its own. */
    public function formerPosition(string $table, string $keyColumn, string $key): ?int
    {
        return null;
    }

    /** Every call opens its own request: nothing stays open between calls. */
    public function close(): void
    {
    }

    /**
     * For /health: a real authenticated call, started now and judged later, so it runs beside the read
     * store's; it gives up at the deadline counted from the start.
     *
     * @return \Closure(): bool
     */
    public function startPing(int $deadlineMs): \Closure
    {
        return $this->connection->startAnswer($deadlineMs);
    }

    /**
     * Nothing to set up: the store keeps its own schema and reads a boundary's instance by EventQL.
     *
     * @param list<string> $consulted
     */
    public function setup(array $consulted = []): void
    {
    }

    /**
     * Newest events first, mapped to the uniform 1003 dev row shape.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        $rows = [];
        foreach ($this->read('/', ['recursive' => true, 'order' => 'antichronological']) as $event) {
            $rows[] = DevRow::of(StoredEvent::fromArray($event));
            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    }
}
