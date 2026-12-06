<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/**
 * One event read back from the store, with the nimbus envelope `{ payload, nimbusMeta }` unwrapped.
 * Both stores hand events over in the CloudEvent shape, so one decoder serves both.
 */
final readonly class StoredEvent
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $id,
        public string $subject,
        public string $type,
        public array $payload,
        public string $correlationId,
        public \DateTimeImmutable $time,
        public string $causationId = '',
    ) {
    }

    /**
     * @param array<string, mixed> $event a CloudEvent as the store sends it
     * @throws UndecodableEvent for an event without id, subject or type, or with data that is no object
     */
    public static function fromArray(array $event): self
    {
        $id = $event['id'] ?? null;
        $subject = $event['subject'] ?? null;
        $type = $event['type'] ?? null;
        if (!is_scalar($id) || preg_match('/^\d+$/', (string) $id) !== 1 || !is_string($subject) || $subject === '' || !is_string($type) || $type === '') {
            throw new UndecodableEvent(sprintf('event %s has no id, subject or type it can be read by', is_scalar($id) ? (string) $id : '?'));
        }
        $data = $event['data'] ?? [];
        if (!is_array($data)) {
            throw new UndecodableEvent(sprintf('event %s (%s): its data is no object', $id, $type));
        }
        $wrapped = array_key_exists('payload', $data) && array_key_exists('nimbusMeta', $data);
        $payload = $wrapped ? $data['payload'] : $data;
        if (!is_array($payload) || ($wrapped && !is_array($data['nimbusMeta']))) {
            throw new UndecodableEvent(sprintf('event %s (%s): its payload is no object', $id, $type));
        }
        try {
            $time = new \DateTimeImmutable(is_string($event['time'] ?? null) ? $event['time'] : 'now');
        } catch (\Exception $e) {
            throw new UndecodableEvent(sprintf('event %s (%s): its time cannot be read', $id, $type), 0, $e);
        }

        return new self(
            (string) $id,
            $subject,
            $type,
            $payload,
            $wrapped ? (string) ($data['nimbusMeta']['correlationid'] ?? '') : '',
            $time,
            $wrapped ? (string) ($data['nimbusMeta']['causationid'] ?? '') : '',
        );
    }
}
