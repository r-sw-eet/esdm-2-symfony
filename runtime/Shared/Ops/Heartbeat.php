<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/** The worker's sign of life: the time written to `$OPS_HEARTBEAT` while it runs its lanes, read by `ops status --alive`. */
final class Heartbeat
{
    public const DEFAULT_PATH = '/tmp/esdm-worker.alive';

    /** A beat older than this means the worker no longer runs its lanes. */
    public const STALE_SECONDS = 30;

    public static function path(): string
    {
        $path = getenv('OPS_HEARTBEAT');

        return is_string($path) && $path !== '' ? $path : self::DEFAULT_PATH;
    }

    public static function beat(?string $path = null): void
    {
        @file_put_contents($path ?? self::path(), gmdate('Y-m-d\TH:i:s\Z'));
    }

    public static function stop(?string $path = null): void
    {
        @unlink($path ?? self::path());
    }

    /** The time of the last beat, or null when there is none. */
    public static function last(?string $path = null): ?int
    {
        $path ??= self::path();
        clearstatcache(true, $path);
        $at = @filemtime($path);

        return $at === false ? null : $at;
    }

    public static function alive(?string $path = null, ?int $now = null): bool
    {
        $at = self::last($path);

        return $at !== null && ($now ?? time()) - $at < self::STALE_SECONDS;
    }
}
