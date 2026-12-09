<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\ConcurrencyViolation;
use App\Shared\IllegalTransition;
use App\Shared\InvalidId;
use App\Shared\InvariantViolation;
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

    /** The same for a race on a boundary, where the losers of a busy one get their turn; not after the deadline. */
    public const BOUNDARY_ATTEMPTS = 16;
    private const BOUNDARY_PAUSE_MS = 25;
    private const BOUNDARY_MAX_PAUSE_MS = 1000;
    private const DEADLINE_MS = 20_000;

    /** @param array<string, array<string, mixed>> $fields the JSON Schema each event type must fit to be read */
    public function __construct(private readonly EventStore $store, private readonly array $fields = EventTypes::FIELDS)
    {
    }

    /**
     * A command that starts a subject. A replayed create, whose causation is already on the subject, is done
     * instead of refused, also when its own first event is what breaks a rule now.
     *
     * @param \Closure(): list<DomainEvent> $decide
     */
    public function create(string $subject, \Closure $decide, string $correlationId, ?string $causation): void
    {
        $this->unlessReplayed($subject, $causation, fn () => $this->store->append($subject, $this->writable($decide()), $correlationId, EventStore::PRISTINE, null, null, $causation));
    }

    /**
     * @param \Closure(list<StoredEvent>): object $fold the aggregate's state from its events
     * @param \Closure(mixed): list<DomainEvent> $decide
     */
    public function mutate(string $command, string $root, string $id, \Closure $fold, \Closure $decide, string $correlationId, ?string $causation): void
    {
        if (!self::isSafeId($id)) {
            throw new IllegalTransition($command, 'undefined');
        }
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
                $this->store->append($subject, $this->writable($events), $correlationId, EventStore::POPULATED, null, $version, $causation);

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
     * @param \Closure(list<DomainEvent>): ?BoundaryCondition $guard throws when a boundary refuses the events
     */
    public function mutateChecked(string $command, string $root, string $id, \Closure $fold, \Closure $decide, \Closure $guard, string $correlationId, ?string $causation, bool $create = false): void
    {
        if (!self::isSafeId($id)) {
            throw $create ? new InvalidId() : new IllegalTransition($command, 'undefined');
        }
        $subject = $root . '/' . $id;
        $write = fn () => $this->checked($command, $subject, $fold, $decide, $guard, $correlationId, $causation, $create);
        $create ? $this->unlessReplayed($subject, $causation, $write) : $write();
    }

    /**
     * @param \Closure(list<StoredEvent>): object $fold
     * @param \Closure(mixed): list<DomainEvent> $decide
     * @param \Closure(list<DomainEvent>): ?BoundaryCondition $guard
     */
    private function checked(string $command, string $subject, \Closure $fold, \Closure $decide, \Closure $guard, string $correlationId, ?string $causation, bool $create): void
    {
        $end = hrtime(true) + self::DEADLINE_MS * 1_000_000;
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
            $events = $this->writable($decide($state));
            $condition = $guard($events);
            try {
                $this->store->append($subject, $events, $correlationId, $create ? EventStore::PRISTINE : EventStore::POPULATED, $condition, $version, $causation);

                return;
            } catch (ConcurrencyViolation $e) {
                // a moved subject lost a race; an unmoved one means the boundary changed, which the next decision reads
                if ($create && $this->loaded($subject, $fold, null)[1] !== null) {
                    throw new SubjectNotPristine($subject, $e);
                }
                if ($attempt >= ($condition === null ? self::ATTEMPTS : self::BOUNDARY_ATTEMPTS) || hrtime(true) > $end) {
                    // a write that touched a boundary ends on it, moved subject or not (0007 section 6)
                    throw $condition === null
                        ? ConcurrencyViolation::lostRaces($command, $e->subject, $attempt, $e)
                        : new InvariantViolation($command, $condition->boundary, null, $attempt);
                }
                usleep($condition === null ? self::backoff($attempt) * 1000 : self::boundaryPause($attempt));
            }
        }
    }

    /** A refused create whose causation is on the subject already took effect the first time. */
    private function unlessReplayed(string $subject, ?string $causation, \Closure $write): void
    {
        try {
            $write();
        } catch (SubjectNotPristine | InvariantViolation $e) {
            if ($causation === null || !$this->store->causedBy($subject, $causation)) {
                throw $e;
            }
        }
    }

    /** Microseconds: a random part of a window that doubles with every attempt, so many writers of one instance spread out. */
    private static function boundaryPause(int $attempt): int
    {
        return random_int(0, min(self::BOUNDARY_MAX_PAUSE_MS, self::BOUNDARY_PAUSE_MS * 2 ** ($attempt - 1)) * 1000);
    }

    /** The pause in milliseconds before deciding again, jittered so racing writers do not collide in lockstep. */
    public static function backoff(int $attempt): int
    {
        return $attempt * 5 + random_int(0, 9);
    }

    /** The id alphabet of every target: the subject segment EventSourcingDB accepts (ASCII letters, digits, _ and -). */
    public const SAFE_ID = '/^[A-Za-z0-9_-]+$/D';

    public static function isSafeId(mixed $id): bool
    {
        return is_string($id) && preg_match(self::SAFE_ID, $id) === 1;
    }

    /** The id a caller gives a create, as the JSON value it sent, must be addressable later (400 INVALID_ID). */
    public static function assertSafeId(mixed $id): string
    {
        return self::isSafeId($id) ? $id : throw new InvalidId();
    }

    /** The id a mutate reads by: one that is not safe names no aggregate, like the empty one. */
    public static function subjectId(mixed $id): string
    {
        return self::isSafeId($id) ? $id : '';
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
