<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** The uniform 0004 `/_dev/events` row of one stored event, the same on every store. */
final class DevRow
{
    /**
     * @param int|null $playhead the event's place in its subject, where the store counts it
     * @return array<string, mixed>
     */
    public static function of(StoredEvent $event, ?int $playhead = null): array
    {
        $segments = array_values(array_filter(explode('/', $event->subject), static fn (string $s): bool => $s !== ''));

        return [
            'id' => $event->id,
            'aggregate' => $segments[0] ?? '',
            'aggregate_id' => $segments[count($segments) - 1] ?? '',
            'playhead' => $playhead,
            'event' => $event->type,
            'payload' => $event->payload,
            'recorded_on' => $event->time->format('Y-m-d\TH:i:s.up'),
        ];
    }
}
