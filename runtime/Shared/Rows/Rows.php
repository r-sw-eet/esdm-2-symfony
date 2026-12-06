<?php

declare(strict_types=1);

namespace App\Shared\Rows;

use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

/**
 * The read store port of every projection (1001 M13): a row is written only when its stored `_position`
 * is absent or older, so an event handled again after a restart changes nothing.
 */
final class Rows
{
    public const POSITION = '_position';

    /** Where an older generator kept the position of a row. */
    private const LEGACY_POSITION = 'revision';

    private const DUPLICATE_KEY = 11000;

    /** @param array<string, mixed> $row */
    public static function upsert(Collection $collection, string $keyField, array $row, int $position): void
    {
        try {
            $collection->replaceOne([$keyField => $row[$keyField]] + self::olderThan($position), [self::POSITION => $position] + $row, ['upsert' => true]);
        } catch (BulkWriteException $e) {
            // the key exists at this position or a later one: the row is already past this event
            if ($e->getCode() !== self::DUPLICATE_KEY) {
                throw $e;
            }
        }
    }

    /** @param array<string, mixed> $set the columns the event changes */
    public static function update(Collection $collection, string $keyField, string $key, array $set, int $position): void
    {
        $collection->updateOne([$keyField => $key] + self::olderThan($position), ['$set' => [self::POSITION => $position] + $set]);
    }

    /** Removes the row unless a later event wrote it. */
    public static function delete(Collection $collection, string $keyField, string $key, int $position): void
    {
        $collection->deleteOne([$keyField => $key] + self::olderThan($position));
    }

    /** @return array<string, mixed>|null the row under the key */
    public static function find(Collection $collection, string $keyField, string $key): ?array
    {
        $doc = $collection->findOne([$keyField => $key], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

        return is_array($doc) ? $doc : null;
    }

    /**
     * The values a field holds over the rows the filter keeps.
     *
     * @param array<string, mixed> $filter
     * @return list<string>
     */
    public static function distinct(Collection $collection, string $field, array $filter = []): array
    {
        return array_values(array_map('strval', $collection->distinct($field, $filter)));
    }

    /** The highest position a row was written at: where a worker without a cursor stopped. */
    public static function lastPosition(Collection $collection): ?int
    {
        $last = null;
        foreach ([self::POSITION, self::LEGACY_POSITION] as $field) {
            $doc = $collection->findOne([$field => ['$exists' => true]], ['sort' => [$field => -1], 'projection' => [$field => 1]]);
            if ($doc !== null) {
                $last = max($last ?? 0, (int) $doc[$field]);
            }
        }

        return $last;
    }

    /** @param list<array{0: array<string, int>, 1?: array<string, mixed>}> $indexes keys and options of each index */
    public static function ensureIndexes(Collection $collection, array $indexes): void
    {
        foreach ($indexes as $index) {
            $collection->createIndex($index[0], $index[1] ?? []);
        }
    }

    /** @return array<string, mixed> the filter of a row the event at this position may still write */
    private static function olderThan(int $position): array
    {
        return ['$or' => [[self::POSITION => ['$lt' => $position]], [self::POSITION => ['$exists' => false]]]];
    }
}
