<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Ops\Telemetry;
use App\Shared\Subscription\Feed;
use App\Shared\ConcurrencyViolation;
use App\Shared\SubjectNotPristine;

/**
 * The event store port on PostgreSQL (1001 M1): one `eventstore` table in global id order, subjects
 * and types as on EventSourcingDB, a hash chain over the rows, and every append under advisory lock
 * 4711, so ids are committed in order and a reader that follows them never misses one.
 *
 * @phpstan-import-type Clause from BoundaryCondition
 */
final class EventStore
{
    public const PRISTINE = 'pristine';
    public const POPULATED = 'populated';
    public const APPEND_LOCK = 4711;
    public const APPEND = 'eventstore_append_batch_v1';
    public const CHANNEL = 'eventstore';

    /** Whether `ops verify` has a chain to check: EventSourcingDB keeps its own. */
    public const HAS_CHAIN = true;

    /** The feed's connections: reads carry the read deadline, and each can listen for new events. */
    public const FEED_CONNECTIONS = 3;
    /** @var list<DeadlineConnection> */
    private array $readers = [];
    private int $nextReader = 0;
    private ?int $pageHead = null;
    private ?DeadlineConnection $probe = null;
    /** The statements run here: those of the store server, or of this process alone. */
    private ?PooledSql $sql = null;
    private bool $served = false;

    public function __construct(private readonly StoreConnection $connection, private readonly string $source)
    {
    }

    /**
     * The table, its hash chain and its functions: what is missing of them.
     *
     * @param list<string> $consulted the event types a boundary reads, indexed by their payloads
     */
    public function setup(array $consulted = []): void
    {
        $change = $this->connection->unbounded();
        try {
            Schema::ensure($this->sql(), $change, $consulted);
        } finally {
            $change->close();
        }
    }

    /** A real connection with the app's credential: a refusal is a configuration error the role exits on (D4). */
    public function probe(): void
    {
        // the app's role must read the event table, not just log in
        $this->sql()->rows('SELECT 1 FROM eventstore LIMIT 1');
    }

    /**
     * The hash chain computed again (1001 M16).
     *
     * @return array{intact: bool, brokenAt: ?string, checked: int, unchecked: int}
     */
    public function verify(): array
    {
        return HashChain::verify($this->sql());
    }

    /** Where a cursor stood in a table an older generator kept in this database, or null. */
    public function formerPosition(string $table, string $keyColumn, string $key): ?int
    {
        if ($this->sql()->rows('SELECT to_regclass(?)::text AS found', [$table])[0]['found'] === null) {
            return null;
        }
        $row = $this->sql()->rows('SELECT position FROM ' . $table . ' WHERE ' . $keyColumn . ' = ?', [$key])[0] ?? null;

        return $row === null ? null : (int) $row['position'];
    }

    /** Closes this process's connections; the next call opens them again. */
    public function close(): void
    {
        $this->closeReaders();
        $this->probe?->close();
        $this->sql?->close();
        $this->connection->close();
    }

    /**
     * For /health: a real authenticated read, started now and judged later, so it runs beside the read
     * store's; it gives up at the deadline counted from the start.
     *
     * @return \Closure(): bool
     */
    public function startPing(int $deadlineMs): \Closure
    {
        $server = $this->served ? null : $this->connection->server();
        if ($server !== null) {
            try {
                $answer = StoreClient::start($server, 'ping', [$deadlineMs], $deadlineMs);
            } catch (\Throwable) {
                return static fn (): bool => false;
            }

            return static function () use ($answer): bool {
                try {
                    return $answer() === true;
                } catch (\Throwable) {
                    return false;
                }
            };
        }
        // kept open between calls, so a probe is one round trip that runs while the read store is asked
        $probe = $this->probe ??= new DeadlineConnection($this->connection->url(), $deadlineMs, $deadlineMs);
        $answer = $probe->later($deadlineMs, static fn () => $probe->rows('SELECT 1 FROM eventstore LIMIT 1'));

        return static function () use ($answer): bool {
            try {
                $answer();

                return true;
            } catch (\Throwable) {
                return false;
            }
        };
    }

    /**
     * @param list<DomainEvent> $events
     * @param BoundaryCondition|null $condition the 0007 instances that must not have moved since the decision read them
     * @param string|null $onEventId the subject's last event when the decision read it: the write refuses a moved subject
     * @param string|null $causation what a reaction's command was caused by; stored with its events, so the command is known when it comes again
     */
    public function append(string $subject, array $events, string $correlationId, ?string $precondition = null, ?BoundaryCondition $condition = null, ?string $onEventId = null, ?string $causation = null): void
    {
        $rows = array_map(static fn (DomainEvent $e): array => [$e->type, json_encode($e->data === [] ? new \stdClass() : $e->data, JSON_THROW_ON_ERROR)], $events);
        Telemetry::write('postgresql', array_column($rows, 1), fn () => $this->call('append', [
            $subject,
            $rows,
            $correlationId,
            $precondition,
            $condition === null ? null : ['boundary' => $condition->boundary, 'position' => $condition->position, 'clauses' => $condition->clauses],
            $onEventId,
            $causation,
        ], StoreConnection::WRITE_DEADLINE_MS));
    }

    /** Whether the subject holds events of the command this causation sent. */
    public function causedBy(string $subject, string $causation): bool
    {
        return (bool) $this->call('causedBy', [$subject, $causation]);
    }

    public function hasEvents(string $subject): bool
    {
        return (bool) $this->call('hasEvents', [$subject]);
    }

    /** The newest event's id, -1 for an empty store: where a subscription that starts at the end begins. */
    public function head(): int
    {
        return (int) $this->call('head', []);
    }

    /**
     * The stored events of 0007 boundary instances, oldest first.
     *
     * @param list<Clause> $clauses
     * @return list<StoredEvent>
     */
    public function query(array $clauses): array
    {
        return array_map(StoredEvent::fromArray(...), (array) $this->call('query', [$clauses]));
    }

    /** @return \Generator<int, StoredEvent> */
    public function load(string $subject): \Generator
    {
        foreach ((array) $this->call('load', [$subject]) as $event) {
            yield StoredEvent::fromArray($event);
        }
    }

    /**
     * Newest events first, mapped to the uniform 1003 dev row shape.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        return array_values((array) $this->call('recent', [$limit]));
    }

    /** The socket of the container's store server, or null when this process talks to the store itself. */
    public function server(): ?string
    {
        return $this->connection->server();
    }

    public function url(): string
    {
        return $this->connection->url();
    }

    /** The same store, its calls run here on the given statements (the store server's pool). */
    public function servedOn(PooledSql $sql): self
    {
        $store = new self(new StoreConnection($this->connection->url()), $this->source);
        $store->sql = $sql;
        $store->served = true;

        return $store;
    }

    /**
     * One call run here, as the store server runs it for a client; every answer is plain data.
     *
     * @param list<mixed> $args
     */
    public function answer(string $op, array $args): mixed
    {
        return match ($op) {
            'append' => self::raise($this->appendBatch([$this->item(...$args)])[0] ?? null),
            'causedBy' => $this->sql()->rows('SELECT 1 FROM eventstore WHERE subject = ? AND causation_id = ? LIMIT 1', [$args[0], $args[1]]) !== [],
            'hasEvents' => $this->sql()->rows('SELECT 1 FROM eventstore WHERE subject = ? LIMIT 1', [$args[0]]) !== [],
            'head' => (int) ($this->sql()->rows('SELECT COALESCE(MAX(id), -1) AS head FROM eventstore')[0]['head'] ?? -1),
            'query' => $this->instanceEvents((array) $args[0]),
            'load' => array_map(self::cloudEvent(...), $this->sql()->rows(self::SELECT . ' WHERE subject = ? ORDER BY id', [$args[0]])),
            'recent' => $this->recentHere((int) $args[0]),
            'ping' => is_array($this->sql()->rows('SELECT 1 FROM eventstore LIMIT 1', [], (int) $args[0])),
            default => throw new \InvalidArgumentException('no event store call ' . $op),
        };
    }

    /**
     * One append as the batch function reads it.
     *
     * @param list<array{0: string, 1: string}> $events each type with its payload as JSON text
     * @param array{boundary: string, position: int, clauses: list<Clause>}|null $condition
     * @return array<string, mixed>
     */
    public function item(string $subject, array $events, string $correlationId, ?string $precondition = null, ?array $condition = null, ?string $onEventId = null, ?string $causation = null): array
    {
        return [
            'subject' => $subject,
            'source' => $this->source,
            'correlation' => $correlationId,
            'causation' => $causation,
            'precondition' => $precondition,
            'onEventId' => $onEventId,
            'conditions' => $condition === null ? [] : [$condition],
            'events' => array_map(static fn (array $e): array => ['type' => $e[0], 'payload' => $e[1]], $events),
        ];
    }

    /**
     * Appends in one transaction and one call, each in its own subtransaction: a refused one leaves the
     * others in. Each answer is null (committed) or the refusal.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>|null>
     */
    public function appendBatch(array $items, int $deadlineMs = StoreConnection::WRITE_DEADLINE_MS): array
    {
        $rows = $this->sql()->rows(
            'SELECT ' . self::APPEND . '(?::jsonb, ?::bigint)::text AS results',
            [json_encode($items, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), self::APPEND_LOCK],
            $deadlineMs,
        );
        $results = json_decode((string) ($rows[0]['results'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);
        if (in_array(SqlFailure::READ_ONLY, array_column(array_filter((array) $results, is_array(...)), 'state'), true)) {
            $this->sql()->renew();
        }

        return array_values(array_map(static fn (mixed $r): ?array => is_array($r) ? $r : null, (array) $results));
    }

    /**
     * Throws the refusal of one append, as the batch function answered it.
     *
     * @param array<string, mixed>|null $result
     */
    public static function raise(?array $result): null
    {
        if ($result === null) {
            return null;
        }
        $subject = (string) ($result['detail'] ?? '');
        if (($result['state'] ?? '') === 'ES409') {
            throw match ($result['message']) {
                'SUBJECT_NOT_PRISTINE' => new SubjectNotPristine($subject),
                'CONCURRENCY_CONFLICT' => new ConcurrencyViolation($subject),
                default => ConcurrencyViolation::broken($subject, $result['message']),
            };
        }

        throw SqlFailure::state((string) ($result['state'] ?? ''), (string) ($result['message'] ?? ''));
    }

    /** @return list<array<string, mixed>> */
    private function recentHere(int $limit): array
    {
        // the playhead is the event's place in its subject, counted on the (subject, id) index
        $rows = $this->sql()->rows(
            'SELECT e.*, (SELECT COUNT(*) FROM eventstore p WHERE p.subject = e.subject AND p.id <= e.id) AS playhead FROM ('
            . self::SELECT . ' ORDER BY id DESC LIMIT ' . max(1, $limit) . ') e ORDER BY e.id DESC',
        );

        return array_map(static fn (array $row): array => DevRow::of(StoredEvent::fromArray(self::cloudEvent($row)), (int) $row['playhead']), $rows);
    }

    /**
     * Sent to the container's store server when there is one, run here otherwise.
     *
     * @param list<mixed> $args
     */
    private function call(string $op, array $args, int $deadlineMs = StoreConnection::READ_DEADLINE_MS): mixed
    {
        $client = $this->served ? null : $this->connection->client();

        return $client === null ? $this->answer($op, $args) : $client->call($op, $args, $deadlineMs);
    }

    private function sql(): PooledSql
    {
        return $this->sql ??= new PooledSql($this->connection->url(), 1);
    }

    /**
     * The events of boundary instances in the CloudEvent shape.
     *
     * @param list<Clause> $clauses
     * @return list<array<string, mixed>>
     */
    private function instanceEvents(array $clauses): array
    {
        $any = $params = [];
        foreach ($clauses as ['type' => $type, 'data' => $data]) {
            $any[] = '(type = ? AND payload @> ?::jsonb)';
            array_push($params, $type, json_encode($data, JSON_THROW_ON_ERROR));
        }
        // literal types, so the planner matches the partial index on them
        $types = implode(', ', array_map(static fn (string $t): string => "'" . str_replace("'", "''", $t) . "'", array_unique(array_column($clauses, 'type'))));

        return array_map(self::cloudEvent(...), $this->sql()->rows(self::SELECT . ' WHERE type IN (' . $types . ') AND (' . implode(' OR ', $any) . ') ORDER BY id', $params));
    }

    /**
     * The events after a position, oldest first, at most $limit and up to the one that brings their payloads to a full
     * page; only those under $root when given.
     *
     * @return list<array<string, mixed>> CloudEvents in the shape EventSourcingDB hands over
     */
    public function after(int $position, int $limit, string $root = '/'): array
    {
        $under = $root === '/' ? '' : ' AND (subject = ? OR starts_with(subject, ?))';
        // the ids in one scan, then one size after the other: the payloads behind the end of the page are never read
        $rows = $this->reader()->rows(
            'WITH RECURSIVE head AS (SELECT COALESCE(MAX(id), -1) AS newest FROM eventstore),
            ids AS MATERIALIZED (
                SELECT id AS event, row_number() OVER (ORDER BY id) AS n
                FROM (SELECT id FROM eventstore WHERE id > ?' . $under . ' ORDER BY id LIMIT ' . max(1, $limit) . ') next
            ),
            page AS (
                SELECT -1::bigint AS event, 0::bigint AS n, 0::bigint AS bytes
                UNION ALL
                SELECT ids.event, ids.n, page.bytes + (SELECT octet_length(payload::text) FROM eventstore WHERE id = ids.event)
                FROM page JOIN ids ON ids.n = page.n + 1 WHERE page.bytes < ' . Feed::PAGE_BYTES . '
            )
            SELECT (SELECT newest FROM head) AS head, page.n, hash, ' . self::COLUMNS . '
            FROM page LEFT JOIN eventstore ON eventstore.id = page.event AND page.n > 0 ORDER BY page.n',
            $root === '/' ? [$position] : [$position, $root, $root . '/'],
        );
        $this->pageHead = (int) $rows[0]['head'];

        return array_map(
            static fn (array $row): array => self::cloudEvent($row) + ['bytes' => strlen((string) $row['payload'])] + ($row['hash'] === null ? [] : ['hash' => (string) $row['hash']]),
            array_slice($rows, 1),
        );
    }

    /** The newest event when the last page was read; null before the first. */
    public function pageHead(): ?int
    {
        return $this->pageHead;
    }

    /** The newest event's id, read on a connection of the feed. */
    public function newest(): int
    {
        return (int) $this->reader()->rows('SELECT COALESCE(MAX(id), -1) AS head FROM eventstore')[0]['head'];
    }

    /**
     * @param list<string> $ids
     * @return array<string, string> the hashes of the events that are there and have one, by id
     */
    public function hashes(array $ids): array
    {
        $rows = $ids === [] ? [] : $this->reader()->rows('SELECT id, hash FROM eventstore WHERE hash IS NOT NULL AND id IN (' . implode(', ', array_map(intval(...), $ids)) . ')');

        return array_column(array_map(static fn (array $row): array => [(string) $row['id'], (string) $row['hash']], $rows), 1, 0);
    }

    /** When one connection of the feed fails, the others may have met the same: the next read opens new ones. */
    public function closeReaders(): void
    {
        $this->pageHead = null;
        foreach ($this->readers as $reader) {
            $reader->close();
        }
    }

    /** The connections of the feed: a burst of other calls never starves them. */
    private function reader(): DeadlineConnection
    {
        $reader = $this->readers[$this->nextReader % self::FEED_CONNECTIONS] ??= $this->connection->bounded();
        $this->nextReader++;

        return $reader;
    }

    /**
     * Waits up to $milliseconds for the store to announce new events (its insert trigger notifies the
     * channel), on the reader's connection; a burst of notifications is one wake-up.
     *
     * @return bool whether to read now
     */
    public function wait(int $milliseconds): bool
    {
        return $this->reader()->wait(self::CHANNEL, $milliseconds);
    }

    private const COLUMNS = "id, source, subject, type, payload, correlation_id, causation_id, to_char(time AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS time";
    private const SELECT = 'SELECT ' . self::COLUMNS . ' FROM eventstore';

    /**
     * A row in the CloudEvent shape both stores hand over, the payload wrapped as nimbus writes it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function cloudEvent(array $row): array
    {
        $payload = Json::decode((string) $row['payload']);
        $meta = array_filter(['correlationid' => (string) $row['correlation_id'], 'causationid' => (string) $row['causation_id']], static fn (string $id): bool => $id !== '');

        return [
            'id' => (string) $row['id'],
            'source' => (string) $row['source'],
            'subject' => (string) $row['subject'],
            'type' => (string) $row['type'],
            'time' => (string) $row['time'],
            // a payload that is no object stays what it is, so decoding it fails where the rule counts it
            'data' => ['payload' => $payload, 'nimbusMeta' => (object) $meta],
        ];
    }
}
