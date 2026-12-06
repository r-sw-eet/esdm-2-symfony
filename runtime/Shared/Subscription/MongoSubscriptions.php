<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use MongoDB\Database;

/**
 * One document per subscription in `subscriptions`: its durable cursor and its state side by side
 * ({_id, position, state, event_id, event_type, error, attempts, since}).
 */
final class MongoSubscriptions implements StatusStore, Cursors, Claims
{
    public const COLLECTION = 'subscriptions';

    public function __construct(private readonly Database $database)
    {
    }

    public function save(array $status): void
    {
        $event = $status['event'] ?? null;
        $this->collection()->updateOne(['_id' => $status['id']], ['$set' => [
            'state' => $status['state'],
            'event_id' => is_array($event) ? (string) $event['id'] : null,
            'event_type' => is_array($event) ? (string) $event['type'] : null,
            'error' => $status['error'] ?? null,
            'attempts' => (int) ($status['attempts'] ?? 0),
            'since' => $status['since'] ?? null,
            'transient_since' => $status['transientSince'] ?? null,
        ]], ['upsert' => true]);
    }

    public function load(string $id): ?array
    {
        $doc = $this->collection()->findOne(['_id' => $id]);

        return $doc === null ? null : self::status((array) $doc);
    }

    public function all(): array
    {
        $out = [];
        foreach ($this->collection()->find(['state' => ['$exists' => true]], ['sort' => ['_id' => 1]]) as $doc) {
            $out[] = self::status((array) $doc);
        }

        return $out;
    }

    /** The last event the subscription handled or passed over, null before the first. */
    public function position(string $id): ?int
    {
        $doc = $this->collection()->findOne(['_id' => $id], ['projection' => ['position' => 1]]);

        return $doc === null || !isset($doc['position']) ? null : (int) $doc['position'];
    }

    /** Moves the cursor forward, never back. */
    public function advance(string $id, int $position): void
    {
        $this->collection()->updateOne(['_id' => $id], ['$max' => ['position' => $position]], ['upsert' => true]);
    }

    /** Gives a subscription without a cursor its start: -1 for the beginning, the store's head for the end. */
    public function claim(string $id, int $position): void
    {
        $this->collection()->updateOne(['_id' => $id], ['$set' => ['claimed' => $position]], ['upsert' => true]);
    }

    public function claimed(string $id): ?int
    {
        $doc = $this->collection()->findOne(['_id' => $id], ['projection' => ['claimed' => 1]]);

        return $doc === null || !isset($doc['claimed']) ? null : (int) $doc['claimed'];
    }

    public function unclaim(string $id): void
    {
        $this->collection()->updateOne(['_id' => $id], ['$unset' => ['claimed' => '']]);
    }

    public function ensure(string $id, int $start): void
    {
        // a cursor holds no position until its first save (blueprint SubscriptionDoc); the null still fixes the start
        $position = $start >= 0 ? $start : null;
        $this->collection()->updateOne(['_id' => $id, 'position' => ['$exists' => false]], ['$set' => ['position' => $position]]);
        $this->collection()->updateOne(['_id' => $id], ['$setOnInsert' => ['position' => $position]], ['upsert' => true]);
    }

    /** A subscription that ran under an old id goes on where it stopped instead of starting again (1001 migration). */
    public function carryOver(string $old, string $new, ?int $position): void
    {
        if ($position === null || $this->position($new) !== null) {
            return;
        }
        $this->collection()->updateOne(['_id' => $new], ['$max' => ['position' => $position]], ['upsert' => true]);
    }

    /** An operator's retry: the halt and its count go, the cursor stays before the event. */
    public function retry(string $id): bool
    {
        $done = $this->collection()->updateOne(['_id' => $id, 'state' => ['$in' => [SubscriptionState::Halted->value, SubscriptionState::Retrying->value]]], ['$set' => self::running()]);

        return $done->getMatchedCount() > 0;
    }

    /** An operator's skip of the event a subscription halted on: the cursor moves past it, the halt goes. */
    public function skip(string $id, string $eventId): bool
    {
        $done = $this->collection()->updateOne(['_id' => $id, 'state' => SubscriptionState::Halted->value, 'event_id' => $eventId], ['$set' => self::running()]);
        if ($done->getMatchedCount() === 0) {
            return false;
        }
        if (preg_match('/^-?\d+$/', $eventId) === 1) {
            $this->advance($id, (int) $eventId);
        }

        return true;
    }

    public function setup(): void
    {
        $this->collection()->createIndex(['state' => 1]);
    }

    /** @return array<string, mixed> */
    private static function running(): array
    {
        return ['state' => SubscriptionState::Running->value, 'event_id' => null, 'event_type' => null, 'error' => null, 'attempts' => 0, 'since' => Failure::now(), 'transient_since' => null];
    }

    /**
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private static function status(array $doc): array
    {
        $eventId = $doc['event_id'] ?? null;

        return [
            'id' => (string) $doc['_id'],
            'state' => (string) ($doc['state'] ?? SubscriptionState::Running->value),
            'event' => $eventId === null ? null : ['id' => (string) $eventId, 'type' => (string) ($doc['event_type'] ?? '')],
            'error' => isset($doc['error']) ? (string) $doc['error'] : null,
            'attempts' => (int) ($doc['attempts'] ?? 0),
            'since' => isset($doc['since']) ? (string) $doc['since'] : null,
            'transientSince' => isset($doc['transient_since']) ? (string) $doc['transient_since'] : null,
            'position' => isset($doc['position']) ? (int) $doc['position'] : null,
        ];
    }

    private function collection(): \MongoDB\Collection
    {
        return $this->database->selectCollection(self::COLLECTION);
    }
}
