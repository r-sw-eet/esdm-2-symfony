<?php

// The clock of the subscriptions of an app under test: KIT_SPEED times as fast as the real one, ahead by KIT_AHEAD ms.

declare(strict_types=1);

namespace App\Shared\Subscription;

function kitSpeed(): float
{
    return (float) (getenv('KIT_SPEED') ?: 1);
}

function microtime(bool $float): float
{
    static $start = null;
    $start ??= (float) getenv('KIT_START') ?: \microtime(true);
    $now = \microtime($float);
    $ahead = is_file($file = (string) getenv('KIT_AHEAD_FILE')) ? (float) file_get_contents($file) / 1000 : 0.0;

    return $start + ($now - $start) * kitSpeed() + $ahead;
}

/**
 * @param array<int, resource>|null $read
 * @param array<int, resource>|null $write
 * @param array<int, resource>|null $except
 */
function stream_select(?array &$read, ?array &$write, ?array &$except, ?int $seconds, ?int $microseconds = null): int|false
{
    if ($seconds === null) {
        return @\stream_select($read, $write, $except, null);
    }
    $wait = (int) (($seconds * 1e6 + (int) $microseconds) / kitSpeed());

    return @\stream_select($read, $write, $except, intdiv($wait, 1_000_000), $wait % 1_000_000);
}

namespace App\Shared\Process;

function microtime(bool $float): float
{
    return \App\Shared\Subscription\microtime($float);
}
