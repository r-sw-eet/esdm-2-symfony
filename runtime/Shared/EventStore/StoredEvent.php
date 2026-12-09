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
        $data = self::properties($event['data'] ?? new \stdClass());
        if ($data === null) {
            throw new UndecodableEvent(sprintf('event %s (%s): its data is no object', $id, $type));
        }
        $wrapped = array_key_exists('payload', $data) && array_key_exists('nimbusMeta', $data);
        $payload = $wrapped ? self::properties($data['payload']) : $data;
        $meta = $wrapped ? self::properties($data['nimbusMeta']) : [];
        if ($payload === null || $meta === null) {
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
            (string) ($meta['correlationid'] ?? ''),
            $time,
            (string) ($meta['causationid'] ?? ''),
        );
    }

    /** @return array<string, mixed>|null null for a value that is no object */
    private static function properties(mixed $value): ?array
    {
        return Json::isObject($value) ? (array) $value : null;
    }
}
