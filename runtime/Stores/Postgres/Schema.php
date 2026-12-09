<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Subscription\StoreFailure;

/**
 * The schema of the event store. Boot reads the catalog first and changes only what is missing: a schema statement
 * queues behind a long reader, and every statement of the app behind that. A probe, /health and `ops` never change it.
 */
final class Schema
{
    /** Both roles make the schema at boot; this lock keeps two processes from racing on it. */
    public const LOCK = 4712;

    /** A schema statement that waits for a table holds up every statement behind it, so it gives up early. */
    public const LOCK_TIMEOUT_MS = 2_000;

    private const NAMESPACE = 'current_schema()::regnamespace';

    private const COLUMNS = [
        'id' => 'BIGSERIAL PRIMARY KEY',
        'source' => 'TEXT NOT NULL',
        'subject' => 'TEXT NOT NULL',
        'type' => 'TEXT NOT NULL',
        'payload' => 'JSONB NOT NULL',
        'correlation_id' => 'TEXT',
        'causation_id' => 'TEXT',
        'time' => 'TIMESTAMPTZ NOT NULL DEFAULT now()',
        'predecessor_hash' => 'TEXT',
        'hash' => 'TEXT',
        'hash_version' => 'INTEGER',
    ];

    /** Columns a table of an older release gets; without another one the table is not the event store's. */
    private const ADDED = ['correlation_id', 'causation_id', 'predecessor_hash', 'hash', 'hash_version'];

    /** Each with its definition as the server prints it, from USING on. */
    private const INDEXES = [
        'eventstore_subject_idx' => 'USING btree (subject, id)',
        'eventstore_causation_idx' => "USING btree (subject, causation_id) WHERE (causation_id <> ''::text)",
    ];

    // PostgreSQL fires triggers in the order of their names, so this one writes after the one of an older release
    private const CHAIN = 'eventstore_hash_chain_v1';
    private const OLDER_CHAIN = 'eventstore_hash_chain';
    private const NOTIFY = 'eventstore_notify';

    private const TRIGGERS = [
        self::CHAIN => 'BEFORE INSERT ON eventstore FOR EACH ROW EXECUTE FUNCTION eventstore_hash_chain_v1()',
        self::NOTIFY => 'AFTER INSERT ON eventstore FOR EACH STATEMENT EXECUTE FUNCTION eventstore_notify()',
    ];

    /** @param list<string> $consulted the event types a boundary reads, indexed by their payloads */
    public static function ensure(Sql $sql, Sql $change, array $consulted): void
    {
        $indexes = self::INDEXES + self::boundaryIndex($consulted);
        $functions = self::functions();
        $have = self::catalog($sql, array_keys($indexes), array_keys($functions));
        // a table of an older generator moves aside, and its events are copied in with their ids
        $patchlevel = in_array('aggregate', $have['columns'], true) && !in_array('subject', $have['columns'], true);
        if ($patchlevel) {
            $have = ['columns' => [], 'needed' => [], 'defaults' => [], 'triggers' => []] + $have;
        }
        $problems = self::problems($have, $indexes);
        if ($problems !== []) {
            throw StoreFailure::misconfigured('PostgreSQL schema: ' . implode('; ', $problems));
        }
        $statements = [...($patchlevel ? self::MOVE_PATCHLEVEL : []), ...self::missing($have, $indexes, $functions, $patchlevel ? self::COPY_PATCHLEVEL : [])];
        if ($statements === []) {
            return;
        }
        // one statement is one transaction, so a lost connection leaves nothing half made
        $change->rows("DO \$schema\$ BEGIN\nPERFORM set_config('lock_timeout', '" . self::LOCK_TIMEOUT_MS . "', true);\nPERFORM pg_advisory_xact_lock(" . self::LOCK . ");\n" . implode(";\n", $statements) . ";\nEND \$schema\$", [], StoreConnection::WRITE_DEADLINE_MS);
    }

    /** The one formula of the chain, version 1: the trigger writes with it, the check reads with it. */
    public static function hashOf(string $row): string
    {
        return "encode(sha256(convert_to(jsonb_build_array({$row}.predecessor_hash, {$row}.id, {$row}.subject, {$row}.type, {$row}.source, {$row}.correlation_id, {$row}.causation_id, {$row}.payload, "
            . "to_char({$row}.time AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"'))::text, 'UTF8')), 'hex')";
    }

    private const MOVE_PATCHLEVEL = [
        'ALTER TABLE eventstore RENAME TO eventstore_patchlevel',
        'ALTER INDEX IF EXISTS eventstore_pkey RENAME TO eventstore_patchlevel_pkey',
        'ALTER SEQUENCE IF EXISTS eventstore_id_seq RENAME TO eventstore_patchlevel_id_seq',
    ];

    private const COPY_PATCHLEVEL = [
        "INSERT INTO eventstore (id, source, subject, type, payload, time) SELECT id, '', '/' || aggregate || '/' || aggregate_id, event, payload::jsonb, recorded_on FROM eventstore_patchlevel ORDER BY id",
        "PERFORM setval(pg_get_serial_sequence('eventstore', 'id'), GREATEST((SELECT COALESCE(MAX(id), 0) FROM eventstore), 1))",
    ];

    /**
     * What the database holds of the schema, read without a lock on the table.
     *
     * @param list<string> $indexes
     * @param list<string> $functions
     * @return array{columns: list<string>, needed: list<string>, defaults: list<string>, triggers: list<string>, functions: array<string, string>, indexes: array<string, array{table: string, definition: string}>}
     */
    private static function catalog(Sql $sql, array $indexes, array $functions): array
    {
        $in = static fn (array $names): string => "('" . implode("', '", $names) . "')";
        $rows = $sql->rows("WITH store AS (SELECT to_regclass(quote_ident(current_schema()) || '.eventstore')::oid AS oid),
            fields AS (SELECT a.* FROM pg_attribute a, store WHERE a.attrelid = store.oid AND a.attnum > 0 AND NOT a.attisdropped)
            SELECT jsonb_build_object(
                'columns', (SELECT COALESCE(jsonb_agg(attname), '[]') FROM fields),
                'needed', (SELECT COALESCE(jsonb_agg(attname) FILTER (WHERE attnotnull), '[]') FROM fields),
                'defaults', (SELECT COALESCE(jsonb_agg(attname) FILTER (WHERE atthasdef), '[]') FROM fields),
                'triggers', (SELECT COALESCE(jsonb_agg(t.tgname), '[]') FROM pg_trigger t, store WHERE t.tgrelid = store.oid AND NOT t.tgisinternal),
                'functions', (SELECT COALESCE(jsonb_object_agg(p.proname, p.prosrc), '{}') FROM pg_proc p WHERE p.pronamespace = " . self::NAMESPACE . ' AND p.proname IN ' . $in($functions) . "),
                'indexes', (SELECT COALESCE(jsonb_object_agg(c.relname, jsonb_build_object('table', COALESCE(i.tablename, 'no index'), 'definition', COALESCE(i.indexdef, ''))), '{}')
                    FROM pg_class c LEFT JOIN pg_indexes i ON i.schemaname = current_schema() AND i.indexname = c.relname
                    WHERE c.relnamespace = " . self::NAMESPACE . ' AND c.relname IN ' . $in($indexes) . ')
            )::text AS catalog');

        return json_decode((string) $rows[0]['catalog'], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * What no schema statement mends: a table or an index of the name that is not the event store's.
     *
     * @param array<string, array<mixed>> $have
     * @param array<string, string> $indexes
     * @return list<string>
     */
    private static function problems(array $have, array $indexes): array
    {
        $problems = [];
        foreach ($indexes as $name => $definition) {
            $index = $have['indexes'][$name] ?? null;
            if ($index !== null && $index['table'] !== 'eventstore') {
                $problems[] = sprintf('the index "%s" belongs to %s, not to eventstore', $name, $index['table']);
            } elseif ($index !== null && !str_ends_with($index['definition'], $definition)) {
                $problems[] = sprintf('the index "%s" on eventstore is "%s", not "%s"', $name, $index['definition'], $definition);
            }
        }
        $lacking = $have['columns'] === [] ? [] : array_diff(array_keys(self::COLUMNS), self::ADDED, $have['columns']);

        return $lacking === [] ? $problems : [...$problems, 'the table eventstore has no column ' . implode(', ', $lacking)];
    }

    /**
     * The statements from what the database holds to this release, each harmless when another process was first.
     *
     * @param array<string, array<mixed>> $have
     * @param array<string, string> $indexes
     * @param array<string, array{0: string, 1: string}> $functions
     * @param list<string> $copy runs before the triggers: what an older generator wrote is never sealed
     * @return list<string>
     */
    private static function missing(array $have, array $indexes, array $functions, array $copy): array
    {
        $statements = [];
        if ($have['columns'] === []) {
            $statements[] = 'CREATE TABLE IF NOT EXISTS eventstore (' . implode(', ', array_map(static fn (string $name, string $type): string => $name . ' ' . $type, array_keys(self::COLUMNS), self::COLUMNS)) . ')';
        } else {
            $changes = [];
            foreach (self::ADDED as $name) {
                if (!in_array($name, $have['columns'], true)) {
                    $changes[] = 'ADD COLUMN IF NOT EXISTS ' . $name . ' ' . self::COLUMNS[$name];
                }
                if (in_array($name, $have['needed'], true)) {
                    $changes[] = 'ALTER COLUMN ' . $name . ' DROP NOT NULL';
                }
                if (in_array($name, $have['defaults'], true)) {
                    $changes[] = 'ALTER COLUMN ' . $name . ' DROP DEFAULT';
                }
            }
            if ($changes !== []) {
                $statements[] = 'ALTER TABLE eventstore ' . implode(', ', $changes);
            }
        }
        array_push($statements, ...$copy);
        foreach (array_diff_key($indexes, $have['indexes']) as $name => $definition) {
            $statements[] = 'CREATE INDEX IF NOT EXISTS ' . $name . ' ON eventstore ' . $definition;
        }
        foreach ($functions as $name => [$head, $body]) {
            if (($have['functions'][$name] ?? null) !== $body) {
                $statements[] = 'CREATE OR REPLACE FUNCTION ' . $name . $head . ' AS $body$' . $body . '$body$ LANGUAGE plpgsql';
            }
        }
        foreach (self::TRIGGERS as $name => $definition) {
            if (!in_array($name, $have['triggers'], true)) {
                $statements[] = 'CREATE OR REPLACE TRIGGER ' . $name . ' ' . $definition;
            }
        }
        if (in_array(self::OLDER_CHAIN, $have['triggers'], true)) {
            $statements[] = 'DROP TRIGGER IF EXISTS ' . self::OLDER_CHAIN . ' ON eventstore';
        }

        return $statements;
    }

    /**
     * A boundary reads its instance's events by their payload; only its own types are indexed.
     *
     * @param list<string> $consulted
     * @return array<string, string>
     */
    private static function boundaryIndex(array $consulted): array
    {
        if ($consulted === []) {
            return [];
        }
        $types = array_map(static fn (string $type): string => "'" . str_replace("'", "''", $type) . "'", $consulted);
        $typed = array_map(static fn (string $type): string => $type . '::text', $types);

        return ['eventstore_boundary_' . substr(sha1(implode(', ', $types)), 0, 12) => 'USING gin (payload jsonb_path_ops) WITH (fastupdate=off) WHERE (type = ' . (count($typed) === 1 ? $typed[0] : 'ANY (ARRAY[' . implode(', ', $typed) . '])') . ')'];
    }

    /**
     * Each release calls the functions of its own version: a changed body needs a new version in its name.
     *
     * @return array<string, array{0: string, 1: string}> the head and the body of each
     */
    private static function functions(): array
    {
        return [
            self::CHAIN => ['() RETURNS trigger', '
                BEGIN
                    SELECT NULLIF(hash, \'\') INTO NEW.predecessor_hash FROM eventstore WHERE id < NEW.id ORDER BY id DESC LIMIT 1;
                    NEW.predecessor_hash := COALESCE(NEW.predecessor_hash, repeat(\'0\', 64));
                    NEW.correlation_id := NULLIF(NEW.correlation_id, \'\');
                    NEW.causation_id := NULLIF(NEW.causation_id, \'\');
                    NEW.time := COALESCE(NEW.time, now());
                    NEW.hash_version := 1;
                    NEW.hash := ' . self::hashOf('NEW') . ';
                    RETURN NEW;
                END '],
            self::NOTIFY => ['() RETURNS trigger', " BEGIN PERFORM pg_notify('" . EventStore::CHANNEL . "', ''); RETURN NULL; END "],
            // group commit: each append in its own subtransaction, so a refused one leaves the others in
            EventStore::APPEND => ['(items JSONB, lock_key BIGINT) RETURNS JSONB', <<<'SQL'

                DECLARE
                    item JSONB;
                    c JSONB;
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
                            FOR c IN SELECT * FROM jsonb_array_elements(item->'conditions') LOOP
                                IF EXISTS (
                                    SELECT 1 FROM eventstore s, jsonb_array_elements(c->'clauses') w
                                    WHERE s.id > (c->>'position')::BIGINT AND s.type = w->>'type' AND s.payload @> (w->'data')
                                ) THEN
                                    RAISE EXCEPTION USING ERRCODE = 'ES409', MESSAGE = 'the boundary ' || (c->>'boundary') || ' changed', DETAIL = item->>'subject';
                                END IF;
                            END LOOP;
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
                END 
                SQL],
        ];
    }
}
