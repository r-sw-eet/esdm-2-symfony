<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use MongoDB\Collection;
use MongoDB\Database;

/** One document per subscription in `subscriptions` (1001 section 4): its position, its status and its counts. */
final class MongoSubscriptions
{
    public const COLLECTION = 'subscriptions';

    public function __construct(private readonly Database $database)
    {
    }

    /** @return array<string, mixed>|null the stored document */
    public function find(string $id): ?array
    {
        return $this->collection()->findOne(['_id' => $id]);
    }

    /**
     * @param list<string> $ids
     * @return array<string, array<string, mixed>> the stored documents by id
     */
    public function all(array $ids): array
    {
        $docs = [];
        foreach ($this->collection()->find(['_id' => ['$in' => $ids]]) as $doc) {
            $docs[(string) $doc['_id']] = $doc;
        }

        return $docs;
    }

    /** The position of the last event the subscription is done with, null before the first. */
    public function load(string $id): ?int
    {
        return $this->find($id)['position'] ?? null;
    }

    /**
     * Moves cursors forward, each with the hash of its event; none moves back, so a late save of an older position
     * does nothing. The skipped events a cursor has passed are forgotten with it.
     *
     * @param array<string, array{position: int, last?: array{id: string, hash: string}|null, passed?: list<string>}> $cursors by subscription
     */
    public function save(array $cursors): void
    {
        $writes = [];
        foreach ($cursors as $id => $cursor) {
            $set = ['position' => $cursor['position']] + (isset($cursor['last']) ? ['last' => $cursor['last']] : []);
            $pull = ($cursor['passed'] ?? []) === [] ? [] : ['$pull' => ['skipped' => ['$in' => $cursor['passed']]]];
            $writes[] = ['updateOne' => [['_id' => $id] + self::before($cursor['position']), ['$set' => $set] + $pull]];
        }
        $this->collection()->bulkWrite($writes, ['ordered' => false]);
    }

    /**
     * Creates the document of every subscription that has none: at the beginning of the log, or at its head for one
     * that starts at the end.
     *
     * @param array<string, 'beginning'|'end'> $starts by subscription
     * @param \Closure(): ?int $head
     */
    public function ensure(array $starts, \Closure $head): void
    {
        $end = null;
        foreach ($starts as $id => $start) {
            if ($this->find($id) !== null) {
                continue;
            }
            $end ??= $start === 'end' ? [$head()] : null;
            $this->collection()->updateOne(
                ['_id' => $id],
                ['$setOnInsert' => ['position' => $start === 'end' ? $end[0] ?? null : null] + self::running()],
                ['upsert' => true],
            );
        }
    }

    /** The cursor of a subscription that was renamed, so a rename never replays history. */
    public function carryOver(string $id, int $position): void
    {
        $this->collection()->updateOne(['_id' => $id], ['$max' => ['position' => $position], '$setOnInsert' => self::running()], ['upsert' => true]);
    }

    /**
     * Writes a status, never over a halt.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $more other update operators
     * @param array<string, mixed> $only a narrower filter in place of "not halted"
     * @return bool whether it was written
     */
    public function write(string $id, array $fields, array $more = [], ?array $only = null): bool
    {
        $done = $this->collection()->updateOne(['_id' => $id] + ($only ?? ['state' => ['$ne' => SubscriptionState::Halted->value]]), ['$set' => $fields] + $more);

        return $done->getMatchedCount() === 1;
    }

    /** @return array<string, mixed> the filter of a cursor that has not reached the position, or has not begun */
    public static function before(int $position): array
    {
        return ['$or' => [['position' => null], ['position' => ['$lt' => $position]]]];
    }

    /** @return array<string, mixed> the status fields of a subscription in no trouble */
    public static function running(): array
    {
        return ['state' => SubscriptionState::Running->value, 'event_id' => null, 'event_type' => null, 'error' => null, 'attempts' => 0, 'since' => Failure::now()];
    }

    private function collection(): Collection
    {
        return $this->database->selectCollection(self::COLLECTION, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    }
}
