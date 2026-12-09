<?php

declare(strict_types=1);

namespace App\Shared\Rows;

use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Driver\Exception\ServerException;

/**
 * The read store port of every projection and query (1001 M13): a row is written only when its stored `_position`
 * is absent or older, so an event handled again never sets a row back.
 */
final class Rows
{
    public const POSITION = '_position';

    /** More rows than any store holds, and still a number MongoDB takes as a count. */
    public const MAX_ROWS = 2 ** 50;

    /** A list is an array and an object stays one, so `{}` and `[]` are told apart. */
    private const AS_ROW = ['typeMap' => ['root' => 'array', 'document' => 'object', 'array' => 'array']];

    /** Where an older release kept the position of a row. */
    private const LEGACY_POSITION = 'revision';
    private const DUPLICATE_KEY = 11000;
    private const COLLECTION_EXISTS = 48;

    /** `$facet` holds at most 100 MB. */
    private const FACET_TOO_LARGE = 4031700;
    private const PAGE_READS = 3;

    /** Rows whose words are read in one step, so that no answer grows with the table. */
    private const WORD_ROWS = 10_000;

    /** One answer document per item, since a page of large rows does not fit into one (16 MB). */
    public const EACH_ITEM = ['$unwind' => ['path' => '$items', 'preserveNullAndEmptyArrays' => true]];

    /** The deletes of a read model: the key of a removed row, the position of its delete and when that was handled. */
    public static function deleted(Collection $rows): Collection
    {
        return new Collection($rows->getManager(), $rows->getDatabaseName(), $rows->getCollectionName() . '_deleted');
    }

    /**
     * The whole row as of the event at `$position`; a row that a later event removed stays removed.
     *
     * @param array<string, mixed> $row
     * @param Collection|null $deleted null for a read model whose rows are never removed
     */
    public static function upsert(Collection $rows, string $keyField, array $row, int $position, ?Collection $deleted = null): void
    {
        $key = $row[$keyField];
        if (self::removedLater($rows, $keyField, $key, $position, $deleted)) {
            return;
        }
        try {
            // not `replaceOne`: the driver refuses an empty key inside an open value there
            $rows->findOneAndReplace([$keyField => $key] + self::olderThan($position), [self::POSITION => $position] + $row, ['upsert' => true, 'projection' => ['_id' => 1]]);
        } catch (ServerException $e) {
            // the key exists at this position or a later one: the row is already past this event
            if ($e->getCode() !== self::DUPLICATE_KEY) {
                throw $e;
            }
        }
        // again, since another worker may have removed it while it was written
        self::removedLater($rows, $keyField, $key, $position, $deleted);
    }

    /** @param array<string, mixed> $set the columns the event changes */
    public static function update(Collection $rows, string $keyField, string $key, array $set, int $position): void
    {
        $rows->findOneAndUpdate([$keyField => $key] + self::olderThan($position), ['$set' => [self::POSITION => $position] + $set], ['projection' => ['_id' => 1]]);
    }

    /** Removes the row unless a later event wrote it, and keeps the position of the delete. */
    public static function delete(Collection $rows, string $keyField, string $key, int $position, Collection $deleted): void
    {
        $deleted->updateOne(['_id' => $key], ['$max' => ['position' => $position], '$set' => ['at' => gmdate('Y-m-d\TH:i:s.v\Z')]], ['upsert' => true]);
        $rows->deleteOne([$keyField => $key] + self::olderThan($position));
    }

    /**
     * One page in the order of the store and the count of every row the filter lets in, from ONE read: a second one
     * could see a row more.
     *
     * @param array<string, mixed> $filter
     * @param array<string, int> $sort
     * @param array<string, mixed> $projection
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function page(Collection $rows, array $filter, array $sort, int $limit, int $offset, array $projection): array
    {
        return self::pageBeside($rows, $filter, $sort, $limit, $offset, $projection, [])[0];
    }

    /**
     * The same with other reads in the one call.
     *
     * @param array<string, mixed> $filter
     * @param array<string, int> $sort
     * @param array<string, mixed> $projection
     * @param array<string, list<array<string, mixed>>> $others
     * @return array{0: array{items: list<array<string, mixed>>, total: int}, 1: array<string, list<array<string, mixed>>>}
     */
    public static function pageBeside(Collection $rows, array $filter, array $sort, int $limit, int $offset, array $projection, array $others): array
    {
        $read = static function (array $fields) use ($rows, $filter, $sort, $limit, $offset, $others): array {
            $read = self::together($rows, ['page' => self::pageOf($filter, $sort, $limit, $offset, $fields)] + $others);

            return [self::pageIn($read['page']), $read];
        };
        try {
            return $read($projection);
        } catch (CommandException $e) {
            if ($e->getCode() !== self::FACET_TOO_LARGE) {
                throw $e;
            }
        }
        for ($attempt = 1; ; $attempt++) {
            [$page, $all] = $read(['_id' => 1, self::POSITION => 1]);
            $items = self::versions($rows, $page['items'], $projection);
            if (count($items) === count($page['items']) || $attempt === self::PAGE_READS) {
                return [['items' => $items] + $page, $all];
            }
        }
    }

    /**
     * The rows as they were when their keys were read; one that changed since is left out.
     *
     * @param list<array<string, mixed>> $keys `_id` and position of each row
     * @param array<string, mixed> $projection
     * @return list<array<string, mixed>>
     */
    private static function versions(Collection $rows, array $keys, array $projection): array
    {
        if ($keys === []) {
            return [];
        }
        $versions = array_map(static fn (array $key): array => ['_id' => $key['_id'], self::POSITION => $key[self::POSITION] ?? null], $keys);
        $found = [];
        foreach ($rows->find(['$or' => $versions], ['projection' => array_diff_key($projection, ['_id' => 0])] + self::AS_ROW) as $row) {
            $id = (string) $row['_id'];
            unset($row['_id']);
            $found[$id] = $row;
        }
        $items = array_map(static fn (array $key): ?array => $found[(string) $key['_id']] ?? null, $keys);

        return array_values(array_filter($items));
    }

    /**
     * @param array<string, mixed> $filter
     * @param array<string, int> $sort
     * @param array<string, mixed> $projection
     * @return list<array<string, mixed>>
     */
    private static function pageOf(array $filter, array $sort, int $limit, int $offset, array $projection): array
    {
        return [
            ['$match' => (object) $filter],
            // ahead of the split, so that the store can take the order from an index
            ['$sort' => $sort],
            ['$facet' => [
                'items' => [['$skip' => $offset], ['$limit' => $limit], ['$project' => $projection]],
                'total' => [['$count' => 'n']],
            ]],
            self::EACH_ITEM,
        ];
    }

    /**
     * The rows a search can match, with the fields it reads; without fields the whole rows.
     *
     * @param array<string, mixed> $words
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $fields
     * @return list<array<string, mixed>>
     */
    public static function candidates(array $words, array $filter, array $fields): array
    {
        return [['$match' => (object) self::both($words, $filter)], ['$project' => ['_id' => 0] + $fields]];
    }

    /**
     * @param list<array<string, mixed>> $read what `EACH_ITEM` gave
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function pageIn(array $read): array
    {
        return [
            'items' => array_map(static fn (object $row): array => (array) $row, array_column($read, 'items')),
            'total' => (int) ($read[0]['total'][0]->n ?? 0),
        ];
    }

    /**
     * @param list<array<string, mixed>> $pipeline
     * @return list<array<string, mixed>>
     */
    public static function aggregate(Collection $rows, array $pipeline): array
    {
        return iterator_to_array($rows->aggregate($pipeline, self::AS_ROW), false);
    }

    /**
     * Reads that do not need each other, in one call: the driver waits for every answer before the next call.
     *
     * @param array<string, list<array<string, mixed>>> $pipelines
     * @return array<string, list<array<string, mixed>>>
     */
    public static function together(Collection $rows, array $pipelines): array
    {
        if (count($pipelines) === 1) {
            return array_map(static fn (array $pipeline): array => self::aggregate($rows, $pipeline), $pipelines);
        }
        $all = [];
        foreach ($pipelines as $name => $pipeline) {
            $tagged = [...$pipeline, ['$addFields' => ['_of' => ['$literal' => $name]]]];
            $all = $all === [] ? $tagged : [...$all, ['$unionWith' => ['coll' => $rows->getCollectionName(), 'pipeline' => $tagged]]];
        }
        $read = array_map(static fn (): array => [], $pipelines);
        foreach ($all === [] ? [] : $rows->aggregate($all, self::AS_ROW) as $doc) {
            $name = $doc['_of'];
            unset($doc['_of']);
            $read[$name][] = $doc;
        }

        return $read;
    }

    /** @return array<string, mixed>|null the row under the key */
    public static function find(Collection $rows, string $keyField, string $key): ?array
    {
        return $rows->findOne([$keyField => $key], self::AS_ROW);
    }

    /**
     * The values a field holds over the rows the filter keeps.
     *
     * @param array<string, mixed> $filter
     * @return list<string>
     */
    public static function distinct(Collection $rows, string $field, array $filter = []): array
    {
        // an index holds an empty list as undefined, and the store answers from the index
        $values = array_filter($rows->distinct($field, $filter), static fn (mixed $v): bool => is_scalar($v));

        return array_values(array_map('strval', $values));
    }

    /**
     * Every word the lists of the rows hold, in steps through a cursor: all of them do not fit into one answer.
     *
     * @param list<string> $paths
     * @return array<array-key, true>
     */
    public static function words(Collection $rows, array $paths): array
    {
        $words = [];
        $after = null;
        $lists = array_map(static fn (string $path): array => ['$cond' => [['$isArray' => '$' . $path], '$' . $path, []]], $paths);
        do {
            $from = $after === null ? [] : ['_id' => ['$gt' => $after]];
            $last = $rows->findOne($from, ['sort' => ['_id' => 1], 'skip' => self::WORD_ROWS - 1, 'projection' => ['_id' => 1]]);
            $step = $last === null ? $from : ['_id' => ($from['_id'] ?? []) + ['$lte' => $last['_id']]];
            foreach (self::aggregate($rows, [
                ['$match' => (object) $step],
                ['$project' => ['word' => ['$concatArrays' => $lists]]],
                ['$unwind' => '$word'],
                ['$group' => ['_id' => '$word']],
            ]) as $doc) {
                $words[(string) $doc['_id']] = true;
            }
            $after = $last['_id'] ?? null;
        } while ($after !== null);

        return $words;
    }

    /**
     * Both filters at once; an empty one adds nothing.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    public static function both(array $a, array $b): array
    {
        return $a === [] ? $b : ($b === [] ? $a : ['$and' => [$a, $b]]);
    }

    /** The highest position a row was written at: where a worker without a cursor stopped. */
    public static function lastPosition(Collection $rows): ?int
    {
        $last = null;
        foreach ([self::POSITION, self::LEGACY_POSITION] as $field) {
            $doc = $rows->findOne([$field => ['$exists' => true]], ['sort' => [$field => -1], 'projection' => [$field => 1]]);
            if ($doc !== null) {
                $last = max($last ?? 0, (int) $doc[$field]);
            }
        }

        return $last;
    }

    public static function ensureCollection(Database $database, string $name): void
    {
        try {
            $database->createCollection($name);
        } catch (CommandException $e) {
            if ($e->getCode() !== self::COLLECTION_EXISTS) {
                throw $e;
            }
        }
    }

    /** @param list<array{0: array<string, int>, 1?: array<string, mixed>}> $indexes keys and options of each index */
    public static function ensureIndexes(Collection $rows, array $indexes): void
    {
        foreach ($indexes as $index) {
            $rows->createIndex($index[0], $index[1] ?? []);
        }
    }

    /** Removed later than this event: a worker may have written the row after the delete and ended, so it goes here. */
    private static function removedLater(Collection $rows, string $keyField, mixed $key, int $position, ?Collection $deleted): bool
    {
        $removed = $deleted?->findOne(['_id' => $key])['position'] ?? null;
        if ($removed === null || $removed < $position) {
            return false;
        }
        $rows->deleteOne([$keyField => $key] + self::olderThan((int) $removed));

        return true;
    }

    /** @return array<string, mixed> the filter of a row the event at this position may still write */
    private static function olderThan(int $position): array
    {
        return ['$or' => [[self::POSITION => ['$lt' => $position]], [self::POSITION => ['$exists' => false]]]];
    }
}
