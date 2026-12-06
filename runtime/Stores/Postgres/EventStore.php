<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Ops\Telemetry;
use App\Shared\ConcurrencyViolation;
use App\Shared\SubjectNotPristine;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureKind;
use App\Shared\Subscription\TransientFailure;

/**
 * The event store port on PostgreSQL (1001 M1): one `eventstore` table in global id order, subjects
 * and types as on EventSourcingDB, a hash chain over the rows, and every append under advisory lock
 * 4711, so ids are committed in order and a reader that follows them never misses one.
 */
final class EventStore
{
    public const PRISTINE = 'pristine';
    public const POPULATED = 'populated';
    public const APPEND_LOCK = 4711;

    /** Both roles create the schema at boot; this lock keeps two processes from racing on it. */
    public const SCHEMA_LOCK = 4712;
    public const CHANNEL = 'eventstore';

    /** The feed's connections: reads carry the read deadline, and each can listen for new events. */
    public const FEED_CONNECTIONS = 3;
    /** @var list<DeadlineConnection> */
    private array $readers = [];
    private int $nextReader = 0;
    private ?DeadlineConnection $probe = null;
    /** The statements of a served store (the store server's pool); a client's store has none. */
    private ?Sql $sql = null;

    public function __construct(private readonly StoreConnection $connection, private readonly string $source)
    {
    }

    /**
     * The table, its hash chain and its notify trigger, created once under the schema lock. A table an
     * older generator (Patchlevel) left moves aside and its events are copied in with their ids.
     *
     * @param list<string> $consulted the event types a boundary reads, indexed by their payloads
     */
    public function setup(array $consulted = []): void
    {
        $this->connection->run(static function (\PDO $pdo) use ($consulted): void {
            $pdo->beginTransaction();
            $pdo->query('SELECT pg_advisory_xact_lock(' . self::SCHEMA_LOCK . ')');
            $columns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'eventstore'")->fetchAll(\PDO::FETCH_COLUMN);
            $old = in_array('aggregate', $columns, true) && !in_array('subject', $columns, true);
            if ($old) {
                $pdo->exec('ALTER TABLE eventstore RENAME TO eventstore_patchlevel');
                $pdo->exec('ALTER INDEX IF EXISTS eventstore_pkey RENAME TO eventstore_patchlevel_pkey');
                $pdo->exec('ALTER SEQUENCE IF EXISTS eventstore_id_seq RENAME TO eventstore_patchlevel_id_seq');
            }
            $pdo->exec('CREATE EXTENSION IF NOT EXISTS pgcrypto');
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS eventstore (
                    id BIGSERIAL PRIMARY KEY,
                    source TEXT NOT NULL,
                    subject TEXT NOT NULL,
                    type TEXT NOT NULL,
                    payload JSONB NOT NULL,
                    correlation_id TEXT NOT NULL DEFAULT '',
                    causation_id TEXT NOT NULL DEFAULT '',
                    time TIMESTAMPTZ NOT NULL DEFAULT now(),
                    predecessor_hash TEXT NOT NULL DEFAULT '',
                    hash TEXT NOT NULL DEFAULT ''
                )
                SQL);
            // each index with its definition as the server prints it, from USING on
            $indexes = [
                'eventstore_subject_idx' => 'USING btree (subject, id)',
                'eventstore_causation_idx' => "USING btree (subject, causation_id) WHERE (causation_id <> ''::text)",
            ];
            $pdo->exec('CREATE INDEX IF NOT EXISTS eventstore_subject_idx ON eventstore (subject, id)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS eventstore_causation_idx ON eventstore (subject, causation_id) WHERE causation_id <> \'\'');
            // the lock is re-entrant here, so the chain stays linear for inserts from outside the store too
            $pdo->exec(str_replace('__LOCK__', (string) self::APPEND_LOCK, <<<'SQL'
                CREATE OR REPLACE FUNCTION eventstore_hash_chain() RETURNS trigger AS $func$
                DECLARE
                    prev TEXT;
                BEGIN
                    PERFORM pg_advisory_xact_lock(__LOCK__);
                    SELECT hash INTO prev FROM eventstore ORDER BY id DESC LIMIT 1;
                    NEW.predecessor_hash := COALESCE(NULLIF(prev, ''), repeat('0', 64));
                    NEW.hash := encode(digest(jsonb_build_array(
                        NEW.predecessor_hash, NEW.subject, NEW.type, NEW.payload,
                        to_char(NEW.time AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
                    )::text, 'sha256'), 'hex');
                    RETURN NEW;
                END $func$ LANGUAGE plpgsql
                SQL));
            $pdo->exec('CREATE OR REPLACE TRIGGER eventstore_hash_chain BEFORE INSERT ON eventstore FOR EACH ROW EXECUTE FUNCTION eventstore_hash_chain()');
            $pdo->exec("CREATE OR REPLACE FUNCTION eventstore_notify() RETURNS trigger AS \$func\$ BEGIN PERFORM pg_notify('" . self::CHANNEL . "', ''); RETURN NULL; END \$func\$ LANGUAGE plpgsql");
            $pdo->exec('CREATE OR REPLACE TRIGGER eventstore_notify AFTER INSERT ON eventstore FOR EACH STATEMENT EXECUTE FUNCTION eventstore_notify()');
            // group commit: each append in its own subtransaction, so a refused one leaves the others in
            $pdo->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION eventstore_append_batch(items JSONB, lock_key BIGINT) RETURNS JSONB AS $func$
                DECLARE
                    item JSONB;
                    e JSONB;
                    head BIGINT;
                    results JSONB := '[]'::jsonb;
                    detail TEXT;
                BEGIN
                    PERFORM pg_advisory_xact_lock(lock_key);
                    FOR item IN SELECT * FROM jsonb_array_elements(items) LOOP
                        BEGIN
                            SELECT MAX(id) INTO head FROM eventstore WHERE subject = item->>'subject';
                            IF item->>'onEventId' IS NOT NULL THEN
                                IF head IS NULL OR head::text <> item->>'onEventId' THEN
                                    RAISE EXCEPTION USING ERRCODE = 'ES409', MESSAGE = 'CONCURRENCY_CONFLICT', DETAIL = item->>'subject';
                                END IF;
                            ELSIF item->>'precondition' = 'pristine' AND head IS NOT NULL THEN
                                RAISE EXCEPTION USING ERRCODE = 'ES409', MESSAGE = 'SUBJECT_NOT_PRISTINE', DETAIL = item->>'subject';
                            ELSIF item->>'precondition' = 'populated' AND head IS NULL THEN
                                RAISE EXCEPTION USING ERRCODE = 'ES409', MESSAGE = 'CONCURRENCY_CONFLICT', DETAIL = item->>'subject';
                            END IF;
                            FOR e IN SELECT * FROM jsonb_array_elements(item->'events') LOOP
                                INSERT INTO eventstore (source, subject, type, payload, correlation_id, causation_id)
                                VALUES (item->>'source', item->>'subject', e->>'type', (e->>'payload')::jsonb, item->>'correlation', item->>'causation');
                            END LOOP;
                            results := results || jsonb_build_array(NULL::jsonb);
                        EXCEPTION WHEN OTHERS THEN
                            GET STACKED DIAGNOSTICS detail = PG_EXCEPTION_DETAIL;
                            results := results || jsonb_build_array(jsonb_build_object('state', SQLSTATE, 'message', SQLERRM, 'detail', detail));
                        END;
                    END LOOP;
                    RETURN results;
                END $func$ LANGUAGE plpgsql
                SQL);
            if ($old) {
                $pdo->exec(<<<'SQL'
                    INSERT INTO eventstore (id, source, subject, type, payload, time)
                    SELECT id, '', '/' || aggregate || '/' || aggregate_id, event, payload::jsonb, recorded_on
                    FROM eventstore_patchlevel ORDER BY id
                    SQL);
                $pdo->exec("SELECT setval(pg_get_serial_sequence('eventstore', 'id'), GREATEST((SELECT COALESCE(MAX(id), 0) FROM eventstore), 1))");
            }
            if ($consulted !== []) {
                // a boundary reads its instance's events by their payload; only its own types are indexed
                $types = implode(', ', array_map(static fn (string $t): string => $pdo->quote($t), $consulted));
                $name = 'eventstore_boundary_' . substr(sha1($types), 0, 12);
                $typed = array_map(static fn (string $t): string => $pdo->quote($t) . '::text', $consulted);
                $indexes[$name] = 'USING gin (payload jsonb_path_ops) WITH (fastupdate=off) WHERE (type = ' . (count($typed) === 1 ? $typed[0] : 'ANY (ARRAY[' . implode(', ', $typed) . '])') . ')';
                $pdo->exec('CREATE INDEX IF NOT EXISTS ' . $name . ' ON eventstore USING gin (payload jsonb_path_ops) WITH (fastupdate = off) WHERE type IN (' . $types . ')');
            }
            self::assertIndexesOnTheTable($pdo, $indexes);
            $pdo->commit();
        });
    }

    /**
     * IF NOT EXISTS skips a name another table or another definition already holds, which leaves the
     * table without its index: that is a schema the app cannot create, and the boot ends on it.
     *
     * @param array<string, string> $indexes each name with its definition from USING on
     */
    private static function assertIndexesOnTheTable(\PDO $pdo, array $indexes): void
    {
        $names = implode(', ', array_map(static fn (string $name): string => (string) $pdo->quote($name), array_keys($indexes)));
        $found = [];
        foreach ($pdo->query('SELECT indexname, tablename, indexdef FROM pg_indexes WHERE schemaname = current_schema() AND indexname IN (' . $names . ')')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $found[$row['indexname']] = $row;
        }
        foreach ($indexes as $name => $definition) {
            $row = $found[$name] ?? null;
            if ($row === null || $row['tablename'] !== 'eventstore') {
                throw new \PDOException(sprintf('SQLSTATE[42P07]: Duplicate table: the index "%s" belongs to %s, not to eventstore', $name, $row !== null ? 'the table "' . $row['tablename'] . '"' : 'another kind of relation'));
            }
            $actual = substr((string) $row['indexdef'], (int) strpos((string) $row['indexdef'], 'USING '));
            if ($actual !== $definition) {
                throw new \PDOException(sprintf('SQLSTATE[42P07]: Duplicate table: the index "%s" on eventstore is "%s", not "%s"', $name, $actual, $definition));
            }
        }
    }

    /** A real connection with the app's credential: a refusal is a configuration error the role exits on (D4). */
    public function probe(): void
    {
        // the app's role must read the event table, not just log in; a fresh database gets the table from the setup next
        $this->connection->run(static function (\PDO $pdo): void {
            if ($pdo->query("SELECT to_regclass('eventstore') IS NOT NULL")->fetchColumn()) {
                $pdo->query('SELECT 1 FROM eventstore LIMIT 1');
            }
        });
    }

    /**
     * The store's own reading of its errors (1002 section 14), by SQLSTATE: a wrong credential, database
     * or table is a misconfiguration, a lost connection, serialization failure or deadlock is transient.
     */
    public static function classify(\Throwable $error, bool $booted = true): ?FailureKind
    {
        if (Failure::isConfiguration($error, !$booted)) {
            return Failure::MISCONFIGURED;
        }

        return Failure::isTransient($error) ? Failure::TRANSIENT : null;
    }

    /** Where a cursor stood in a table an older generator kept in this database, or null. */
    public function formerPosition(string $table, string $keyColumn, string $key): ?int
    {
        return $this->connection->run(static function (\PDO $pdo) use ($table, $keyColumn, $key): ?int {
            if ($pdo->query('SELECT to_regclass(' . $pdo->quote($table) . ')')->fetchColumn() === null) {
                return null;
            }
            $row = $pdo->prepare('SELECT position FROM ' . $table . ' WHERE ' . $keyColumn . ' = ?');
            $row->execute([$key]);
            $position = $row->fetchColumn();

            return $position === false ? null : (int) $position;
        });
    }

    /** Closes this process's connections; the next call opens them again. */
    public function close(): void
    {
        foreach ($this->readers as $reader) {
            $reader->close();
        }
        $this->probe?->close();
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
     * @param list<BoundaryCondition> $conditions 0007 boundaries that must not have moved since the decision read them
     * @param string|null $onEventId the subject's last event when the decision read it: the write refuses a moved subject
     * @param string|null $causation what a reaction's command was caused by; stored with its events, so the command is known when it comes again
     */
    public function append(string $subject, array $events, string $correlationId, ?string $precondition = null, array $conditions = [], ?string $onEventId = null, ?string $causation = null): void
    {
        $rows = array_map(static fn (DomainEvent $e): array => [$e->type, json_encode($e->data === [] ? new \stdClass() : $e->data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)], $events);
        Telemetry::write('postgresql', array_column($rows, 1), fn () => $this->call('append', [
            $subject,
            $rows,
            $correlationId,
            $precondition,
            array_map(static fn (BoundaryCondition $c): array => [$c->boundary, $c->keys, $c->position], $conditions),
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

    /** The id of the newest event in the store, or -1 when it is empty (the 0007 read position). */
    public function position(): int
    {
        return $this->head();
    }

    /** The newest event's id, -1 for an empty store: where a subscription that starts at the end begins. */
    public function head(): int
    {
        return (int) $this->call('head', []);
    }

    /**
     * The stored events of one 0007 boundary instance, oldest first.
     *
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     * @return list<StoredEvent>
     */
    public function query(string $boundary, array $keys): array
    {
        return array_map(StoredEvent::fromArray(...), (array) $this->call('query', [$boundary, $keys]));
    }

    /** @return \Generator<int, StoredEvent> */
    public function load(string $subject): \Generator
    {
        foreach ((array) $this->call('load', [$subject]) as $event) {
            yield StoredEvent::fromArray($event);
        }
    }

    /**
     * Newest events first, mapped to the uniform 0004 dev row shape.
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
    public function servedOn(Sql $sql): self
    {
        $store = new self(new StoreConnection($this->connection->url()), $this->source);
        $store->sql = $sql;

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
            'append' => $this->appendHere(...$args),
            'causedBy' => $this->sql()->rows('SELECT 1 FROM eventstore WHERE subject = ? AND causation_id = ? LIMIT 1', [$args[0], $args[1]]) !== [],
            'hasEvents' => $this->sql()->rows('SELECT 1 FROM eventstore WHERE subject = ? LIMIT 1', [$args[0]]) !== [],
            'head' => (int) ($this->reads()->rows('SELECT COALESCE(MAX(id), -1) AS head FROM eventstore')[0]['head'] ?? -1),
            'query' => $this->instanceEvents($this->reads(), (string) $args[0], (array) $args[1], -1),
            'load' => array_map(self::cloudEvent(...), $this->sql()->rows(self::SELECT . ' WHERE subject = ? ORDER BY id', [$args[0]])),
            'recent' => $this->recentHere((int) $args[0]),
            default => throw new \InvalidArgumentException('no event store call ' . $op),
        };
    }

    /**
     * One append as the batch function reads it.
     *
     * @param list<array{0: string, 1: string}> $events each type with its payload as JSON text
     * @param list<mixed> $conditions
     * @return array<string, mixed>
     */
    public function item(string $subject, array $events, string $correlationId, ?string $precondition = null, array $conditions = [], ?string $onEventId = null, ?string $causation = null): array
    {
        return [
            'subject' => $subject,
            'source' => $this->source,
            'correlation' => $correlationId,
            'causation' => $causation ?? '',
            'precondition' => $precondition,
            'onEventId' => $onEventId,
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
    public function appendBatch(array $items, ?Sql $on = null): array
    {
        $rows = ($on ?? $this->sql())->rows(
            'SELECT eventstore_append_batch(?::jsonb, ?::bigint) AS results',
            [json_encode($items, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), self::APPEND_LOCK],
            StoreConnection::WRITE_DEADLINE_MS,
        );
        $results = json_decode((string) ($rows[0]['results'] ?? '[]'), true, 512, JSON_THROW_ON_ERROR);

        return array_values(array_map(static fn (mixed $r): ?array => is_array($r) ? $r : null, (array) $results));
    }

    /**
     * Throws the refusal of one append, as the batch function answered it.
     *
     * @param array<string, mixed>|null $result
     */
    public static function raise(?array $result): void
    {
        if ($result === null) {
            return;
        }
        $subject = (string) ($result['detail'] ?? '');
        if (($result['state'] ?? '') === 'ES409') {
            throw ($result['message'] ?? '') === 'SUBJECT_NOT_PRISTINE' ? new SubjectNotPristine($subject) : new ConcurrencyViolation($subject);
        }

        throw new \PDOException(sprintf('SQLSTATE[%s]: %s', (string) ($result['state'] ?? ''), (string) ($result['message'] ?? '')));
    }

    /**
     * An unguarded append is one item of the batch function; a guarded one first reads its boundaries
     * under the append lock, in the same transaction.
     *
     * @param list<array{0: string, 1: string}> $events
     * @param list<array{0: class-string, 1: array<string, mixed>, 2: int}> $conditions
     */
    private function appendHere(string $subject, array $events, string $correlationId, ?string $precondition = null, array $conditions = [], ?string $onEventId = null, ?string $causation = null): null
    {
        $item = $this->item($subject, $events, $correlationId, $precondition, [], $onEventId, $causation);
        if ($conditions === []) {
            self::raise($this->appendBatch([$item])[0] ?? null);

            return null;
        }
        $this->sql()->transaction(function (Sql $tx) use ($subject, $conditions, $item): void {
            $tx->rows('SELECT pg_advisory_xact_lock(' . self::APPEND_LOCK . ')');
            foreach ($conditions as [$boundary, $keys, $position]) {
                if ($this->instanceEvents($tx, $boundary, $keys, (int) $position) !== []) {
                    throw new ConcurrencyViolation($subject);
                }
            }
            self::raise($this->appendBatch([$item], $tx)[0] ?? null);
        });

        return null;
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
        $client = $this->sql === null ? $this->connection->client() : null;

        return $client === null ? $this->answer($op, $args) : $client->call($op, $args, $deadlineMs);
    }

    private function sql(): Sql
    {
        return $this->sql ??= new PdoSql($this->connection);
    }

    /** The reads that end at the client's deadline: on the pool when served, on a feed connection otherwise. */
    private function reads(): Sql
    {
        return $this->sql ?? $this->reader();
    }

    /**
     * The events of one boundary instance after a position, in the CloudEvent shape: the payload
     * containment narrows, belongs() judges.
     *
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     * @return list<array<string, mixed>>
     */
    private function instanceEvents(Sql $sql, string $boundary, array $keys, int $after): array
    {
        $select = self::instanceSelect($boundary, $keys, $after);
        if ($select === null) {
            return [];
        }

        return array_map(self::cloudEvent(...), self::belonging($boundary, $keys, $sql->rows(...$select)));
    }

    /**
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     * @return array{0: string, 1: list<mixed>}|null the statement and its parameters, null when no event can belong
     */
    private static function instanceSelect(string $boundary, array $keys, int $after): ?array
    {
        $any = [];
        $params = [$after];
        foreach ($boundary::contains($keys) as $type => $documents) {
            foreach ($documents as $document) {
                $any[] = '(type = ? AND payload @> ?::jsonb)';
                array_push($params, $type, json_encode($document, JSON_THROW_ON_ERROR));
            }
        }
        if ($any === []) {
            return null;
        }
        // literal types, so the planner matches the partial index on them
        $types = implode(', ', array_map(static fn (string $t): string => "'" . str_replace("'", "''", $t) . "'", array_keys($boundary::TYPES)));
        $sql = self::SELECT . ' WHERE id > ? AND type IN (' . $types . ') AND (' . implode(' OR ', $any) . ') ORDER BY id';

        return [$sql, $params];
    }

    /**
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function belonging(string $boundary, array $keys, array $rows): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($boundary, $keys): bool {
            $payload = json_decode((string) $row['payload'], true);
            $name = $boundary::TYPES[$row['type']] ?? null;

            return $name !== null && is_array($payload) && $boundary::belongs($name, $payload, $keys);
        }));
    }

    /**
     * The events after a position, oldest first, at most $limit; only those under $root when given.
     *
     * @return list<array<string, mixed>> CloudEvents in the shape EventSourcingDB hands over
     */
    public function after(int $position, int $limit, string $root = '/'): array
    {
        $under = $root === '/' ? '' : ' AND (subject = ? OR starts_with(subject, ?))';

        return array_map(self::cloudEvent(...), $this->reader()->rows(
            self::SELECT . ' WHERE id > ?' . $under . ' ORDER BY id LIMIT ' . max(1, $limit),
            $root === '/' ? [$position] : [$position, $root, $root . '/'],
        ));
    }

    /** The reads that must end at the client's deadline: the feed, the boundary reads, the health probe. */
    private function reader(): DeadlineConnection
    {
        $reader = $this->readers[$this->nextReader % self::FEED_CONNECTIONS] ??= $this->connection->bounded();
        $this->nextReader++;

        return $reader;
    }

    /**
     * Waits up to $milliseconds for the store to announce new events (its insert trigger notifies the
     * channel), on the reader's connection; a burst of notifications is one wake-up.
     */
    public function wait(int $milliseconds): void
    {
        $this->reader()->wait(self::CHANNEL, $milliseconds);
    }

    private const SELECT = "SELECT id, source, subject, type, payload, correlation_id, causation_id, to_char(time AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS time FROM eventstore";

    /**
     * A row in the CloudEvent shape both stores hand over, the payload wrapped as nimbus writes it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function cloudEvent(array $row): array
    {
        $payload = json_decode((string) $row['payload'], true);
        $meta = ['correlationid' => (string) $row['correlation_id']] + ((string) $row['causation_id'] === '' ? [] : ['causationid' => (string) $row['causation_id']]);

        return [
            'id' => (string) $row['id'],
            'source' => (string) $row['source'],
            'subject' => (string) $row['subject'],
            'type' => (string) $row['type'],
            'time' => (string) $row['time'],
            // a payload that is no object stays what it is, so decoding it fails where the rule counts it
            'data' => ['payload' => $payload, 'nimbusMeta' => $meta],
        ];
    }
}
