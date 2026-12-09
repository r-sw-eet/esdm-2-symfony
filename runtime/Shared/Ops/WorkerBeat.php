<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Subscription\Failure;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Database;
use MongoDB\Driver\Exception\Exception as MongoFailure;

/**
 * The worker's sign of life in the read store, where the api sees that the worker is gone. Both sides go by the clock
 * of the store, since they may run on two machines.
 */
final class WorkerBeat
{
    public const EVERY_MS = 10_000;
    public const STALE_MS = 60_000;

    private const COLLECTION = 'heartbeats';
    private const ID = 'worker';

    private static float $stored = -INF;

    /** On a handle that waits as long as /health does, since the supervisor must not stand. A beat that fails shows as a missing one. */
    public static function store(): void
    {
        // the first turn of the supervisor comes right after the beats of the preparation
        if (hrtime(true) / 1e6 - self::$stored < self::EVERY_MS - 1000) {
            return;
        }
        try {
            HealthController::handles((string) getenv('MONGO_URL'), (string) getenv('MONGO_DB'), microtime(true))()
                ?->selectCollection(self::COLLECTION)->updateOne(['_id' => self::ID], ['$currentDate' => ['at' => true]], ['upsert' => true]);
            self::$stored = hrtime(true) / 1e6;
        } catch (MongoFailure) {
        }
    }

    /**
     * Beats while the worker prepares the read store, which may take long and holds up every other turn.
     *
     * @param \Closure(): void $work
     * @param bool $alive whether the container counts as healthy: the api starts then, so every subscription needs its start before
     */
    public static function during(\Closure $work, bool $alive): void
    {
        $async = pcntl_async_signals(true);
        $seconds = intdiv(self::EVERY_MS, 1000);
        $beat = static function () use ($seconds, $alive): void {
            if ($alive) {
                Heartbeat::beat();
            }
            self::store();
            pcntl_alarm($seconds);
        };
        pcntl_signal(SIGALRM, $beat);
        $beat();
        try {
            $work();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }
    }

    /** @return list<array{id: string, since: string, error: string}> the worker when it is silent for too long; without a beat the start of this role counts */
    public static function silent(Database $database): array
    {
        $beat = iterator_to_array($database->selectCollection(self::COLLECTION)->aggregate([
            ['$match' => ['_id' => self::ID]],
            ['$project' => ['at' => 1, 'age' => ['$subtract' => ['$$NOW', '$at']]]],
        ]), false)[0] ?? null;
        if ($beat !== null) {
            $at = $beat['at'] instanceof UTCDateTime ? (float) (string) $beat['at'] : 0.0;
            $age = (int) $beat['age'];
        } else {
            $now = microtime(true) * 1000;
            $at = (float) (getenv('APP_STARTED_AT') ?: $now / 1000) * 1000;
            $age = $now - $at;
        }

        return $age <= self::STALE_MS ? [] : [['id' => self::ID, 'since' => Failure::now($at), 'error' => sprintf('no heartbeat for %d s', self::STALE_MS / 1000)]];
    }
}
