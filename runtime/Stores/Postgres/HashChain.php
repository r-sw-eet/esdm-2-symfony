<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** Computes the hash chain again and names the first event that breaks it. */
final class HashChain
{
    /** Rows of one read. */
    public const VERIFY_PAGE = 5_000;

    /**
     * From the first row of version 1 on; the rows of older releases before it are counted. It reads in pages up to the
     * head at its start: one long read would hold up a schema change, and that all appends.
     *
     * @return array{intact: bool, brokenAt: ?string, checked: int, unchecked: int}
     */
    public static function verify(Sql $sql): array
    {
        $head = (int) $sql->rows('SELECT COALESCE(MAX(id), 0) AS head FROM eventstore')[0]['head'];
        $page = "WITH page AS (
                SELECT id, predecessor_hash, hash, hash_version, subject, type, source, correlation_id, causation_id, payload, time FROM eventstore WHERE id > ?::bigint AND id <= ?::bigint ORDER BY id LIMIT " . self::VERIFY_PAGE . "
            ), chain AS (
                SELECT id, hash, ?::boolean OR COALESCE(bool_or(hash_version = 1) OVER (ORDER BY id), false) AS sealed,
                    hash_version IS DISTINCT FROM 1
                        OR hash IS DISTINCT FROM " . Schema::hashOf('page') . "
                        OR predecessor_hash IS DISTINCT FROM COALESCE(NULLIF(lag(hash, 1, ?::text) OVER (ORDER BY id), ''), repeat('0', 64)) AS bad
                FROM page
            )
            SELECT count(*)::int AS rows, max(id) AS last, (array_agg(hash ORDER BY id DESC))[1] AS hash,
                min(id) FILTER (WHERE sealed AND bad) AS broken, (count(*) FILTER (WHERE sealed))::int AS checked
            FROM chain";
        $after = 0;
        $before = null;
        $broken = null;
        $checked = $unchecked = 0;
        do {
            $row = $sql->rows($page, [$after, $head, $checked > 0 ? 'true' : 'false', $before])[0];
            $checked += (int) $row['checked'];
            $unchecked += (int) $row['rows'] - (int) $row['checked'];
            $broken ??= $row['broken'] === null ? null : (string) $row['broken'];
            [$after, $before] = [(int) $row['last'], $row['hash']];
        } while ((int) $row['rows'] === self::VERIFY_PAGE);

        return ['intact' => $broken === null, 'brokenAt' => $broken, 'checked' => $checked, 'unchecked' => $unchecked];
    }
}
