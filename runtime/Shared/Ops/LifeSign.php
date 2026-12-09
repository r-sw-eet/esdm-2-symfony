<?php

declare(strict_types=1);

namespace App\Shared\Ops;

/** What a lane tells the supervisor each time one of its loops turns: a byte per loop on a pipe of its own. */
final class LifeSign
{
    public const RUNNER = 'r';
    public const FEED = 'f';
    public const EVERY_MS = 1000;

    /** Where the supervisor hands the pipe over; a lane started by hand has none. */
    public const DESCRIPTOR = 3;
    public const VARIABLE = 'WORKER_LIFE_SIGNS';

    /** @var resource|false|null */
    private static $pipe = null;
    private static float $given = 0.0;

    /** At most one a second, however often the loop turns. */
    public static function give(string $loop): void
    {
        $now = microtime(true) * 1000;
        if (abs($now - self::$given) < self::EVERY_MS) {
            return;
        }
        self::$given = $now;
        if (self::$pipe === null) {
            self::$pipe = getenv(self::VARIABLE) === '1' ? @fopen('php://fd/' . self::DESCRIPTOR, 'w') : false;
            if (self::$pipe !== false) {
                stream_set_blocking(self::$pipe, false);
            }
        }
        if (self::$pipe !== false) {
            @fwrite(self::$pipe, $loop);
        }
    }
}
