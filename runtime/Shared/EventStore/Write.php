<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\ConcurrencyViolation;
use App\Shared\IllegalTransition;
use App\Shared\MalformedSubject;
use App\Shared\InvalidId;
use App\Shared\SubjectNotPristine;
use App\Shared\Subscription\Causation;
use Symfony\Component\Uid\Uuid;

/**
 * Command handling over the store (1001 M2): a create appends to a pristine subject, a mutate appends
 * while the subject is on the event it decided on, and decides again after a lost race.
 */
final class Write
{
    /** A write that lost its subject to another decides again on the newer state, this often. */
    public const ATTEMPTS = 3;

    /** @param array<string, array<string, string|array{0: string, 1: mixed}>> $fields what each event type must fit to be read */
    public function __construct(private readonly EventStore $store, private readonly array $fields = EventTypes::FIELDS)
    {
    }

    /**
     * A command that starts a subject. A replayed create, whose causation is already on the subject,
     * is done instead of refused.
     *
     * @param list<DomainEvent> $events
     */
    public function create(string $subject, array $events, string $correlationId, ?string $causation): void
    {
        try {
            $this->store->append($subject, $this->writable($events), $correlationId, EventStore::PRISTINE, [], null, $causation);
        } catch (SubjectNotPristine $e) {
            if ($causation === null || !$this->store->causedBy($subject, $causation)) {
                throw $e;
            }
        }
    }

    /**
     * @param \Closure(list<StoredEvent>): object $fold the aggregate's state from its events
     * @param \Closure(mixed): list<DomainEvent> $decide
     */
    public function mutate(string $command, string $root, string $id, \Closure $fold, \Closure $decide, string $correlationId, ?string $causation): void
    {
        self::assertSafeId($id);
        $subject = $root . '/' . $id;
        for ($attempt = 1; ; $attempt++) {
            [$state, $version, $done] = $this->loaded($subject, $fold, $causation);
            if ($done) {
                return;
            }
            // a subject without events holds no aggregate: the family answer, before deciding
            if ($version === null) {
                throw new IllegalTransition($command, 'undefined');
            }
            $events = $decide($state);
            try {
                $this->store->append($subject, $this->writable($events), $correlationId, EventStore::POPULATED, [], $version, $causation);

                return;
            } catch (ConcurrencyViolation $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw ConcurrencyViolation::lostRaces($command, $e->subject, self::ATTEMPTS, $e);
                }
                usleep(self::backoff($attempt) * 1000);
            }
        }
    }

    /**
     * A create or mutate that 0007 boundaries check: the append holds only while no touched instance
     * moved; the subject is read again to tell a lost race from a moved boundary.
     *
     * @param \Closure(list<StoredEvent>): object $fold
     * @param \Closure(mixed): list<DomainEvent> $decide
     * @param \Closure(list<DomainEvent>): list<BoundaryCondition> $conditions
     * @param \Closure(): \Throwable $refuse the refusal once the boundary kept moving
     */
    public function mutateChecked(string $command, string $root, string $id, \Closure $fold, \Closure $decide, \Closure $conditions, \Closure $refuse, string $correlationId, ?string $causation, bool $create = false): void
    {
        self::assertSafeId($id);
        $subject = $root . '/' . $id;
        try {
            for ($attempt = 1; ; $attempt++) {
                if ($create) {
                    [$state, $version] = [$fold([]), null];
                } else {
                    [$state, $version, $done] = $this->loaded($subject, $fold, $causation);
                    if ($done) {
                        return;
                    }
                    if ($version === null) {
                        throw new IllegalTransition($command, 'undefined');
                    }
                }
                $events = $decide($state);
                $checked = $conditions($events);
                try {
                    $this->store->append($subject, $this->writable($events), $correlationId, $create ? EventStore::PRISTINE : EventStore::POPULATED, $checked, $version, $causation);

                    return;
                } catch (ConcurrencyViolation $e) {
                    // a moved subject lost a race; an unmoved one means the boundary changed, which the next decision reads
                    $moved = $this->loaded($subject, $fold, null)[1] !== $version;
                    if ($create && $moved) {
                        throw new SubjectNotPristine($subject, $e);
                    }
                    if ($attempt >= self::ATTEMPTS) {
                        // a write that touched a boundary ends on it, moved subject or not (0007 §6)
                        throw $checked === [] ? ConcurrencyViolation::lostRaces($command, $e->subject, self::ATTEMPTS, $e) : $refuse();
                    }
                    usleep(self::backoff($attempt) * 1000);
                }
            }
        } catch (SubjectNotPristine $e) {
            if (!$create || $causation === null || !$this->store->causedBy($subject, $causation)) {
                throw $e;
            }
        }
    }

    /** The pause in milliseconds before deciding again, jittered so racing writers do not collide in lockstep. */
    public static function backoff(int $attempt): int
    {
        return $attempt * 5 + random_int(0, 9);
    }

    /** The id alphabet of every target: the subject segment EventSourcingDB accepts (ASCII letters, digits, _ and -). */
    public const SAFE_ID = '/^[A-Za-z0-9_-]+$/';

    /** A caller-assigned identity of a create must be addressable later (400 INVALID_ID). */
    public static function assertCallerId(string $id): void
    {
        if (preg_match(self::SAFE_ID, $id) !== 1) {
            throw new InvalidId($id);
        }
    }

    /** An id may not hold a separator: it would address another subject below the aggregate's root. */
    public static function assertSafeId(string $id): void
    {
        if (str_contains($id, '/')) {
            throw new MalformedSubject($id);
        }
    }

    /** A new id; for a command a reaction sent, the same id whenever that reaction is handed in again. */
    public static function mintedId(?string $causation): string
    {
        return $causation === null ? Uuid::v7()->toRfc4122() : Causation::mintedId($causation);
    }

    /**
     * Whether the subject already holds the events of the command this causation sent.
     *
     * @param iterable<StoredEvent> $events
     */
    public static function replayed(iterable $events, ?string $causation): bool
    {
        if ($causation === null) {
            return false;
        }
        foreach ($events as $event) {
            if ($event->causationId === $causation) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \Closure(list<StoredEvent>): object $fold
     * @return array{0: object, 1: ?string, 2: bool} the state, the id of its last event, and whether the causation is in
     */
    private function loaded(string $subject, \Closure $fold, ?string $causation): array
    {
        $events = iterator_to_array($this->store->load($subject), false);
        $last = $events === [] ? null : $events[count($events) - 1]->id;

        return [$fold($events), $last, self::replayed($events, $causation)];
    }

    /**
     * @param list<DomainEvent> $events
     * @return list<DomainEvent>
     * @throws SchemaMismatch
     */
    private function writable(array $events): array
    {
        foreach ($events as $event) {
            EventSchema::assertWritable($event, $this->fields);
        }

        return $events;
    }
}
