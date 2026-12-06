<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

use App\Shared\Ops\Telemetry;
use App\Shared\ConcurrencyViolation;
use App\Shared\MalformedSubject;
use App\Shared\SubjectNotPristine;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureKind;
use App\Shared\Subscription\TransientFailure;
use Thenativeweb\Eventsourcingdb\Bound;
use Thenativeweb\Eventsourcingdb\BoundType;
use Thenativeweb\Eventsourcingdb\Client;
use Thenativeweb\Eventsourcingdb\CloudEvent;
use Thenativeweb\Eventsourcingdb\EventCandidate;
use Thenativeweb\Eventsourcingdb\IsEventQlQueryTrue;
use Thenativeweb\Eventsourcingdb\IsSubjectOnEventId;
use Thenativeweb\Eventsourcingdb\IsSubjectPopulated;
use Thenativeweb\Eventsourcingdb\IsSubjectPristine;
use Thenativeweb\Eventsourcingdb\Order;
use Thenativeweb\Eventsourcingdb\ReadEventsOptions;

/**
 * The event store port on EventSourcingDB (1001 M1): appends the decider's events under a subject with
 * a write precondition and replays subjects for command handling. The wire format matches the nimbus
 * codegens: data = { payload, nimbusMeta: { correlationid, causationid } }.
 */
final class EventStore
{
    public const PRISTINE = 'pristine';
    public const POPULATED = 'populated';

    private readonly Client $client;
    /** The feed's reads on a client of their own: the SDK allows one request in flight per client. */
    private readonly Client $reader;

    public function __construct(private readonly StoreConnection $connection, private readonly string $source)
    {
        $this->client = $connection->client();
        $this->reader = $connection->client();
    }

    /**
     * @param list<DomainEvent> $events
     * @param list<BoundaryCondition> $conditions 0007 boundaries that must not have moved since the decision read them
     * @param string|null $onEventId the subject's last event when the decision read it: the write refuses a moved subject
     * @param string|null $causation what a reaction's command was caused by; stored with its events, so the command is known when it comes again
     */
    public function append(string $subject, array $events, string $correlationId, ?string $precondition = null, array $conditions = [], ?string $onEventId = null, ?string $causation = null): void
    {
        $candidates = [];
        foreach ($events as $event) {
            $candidates[] = new EventCandidate(
                $this->source,
                $subject,
                $event->type,
                [
                    'payload' => $event->data === [] ? new \stdClass() : $event->data,
                    'nimbusMeta' => ['correlationid' => $correlationId] + ($causation === null ? [] : ['causationid' => $causation]),
                ],
            );
        }

        $preconditions = match (true) {
            $onEventId !== null => [new IsSubjectOnEventId($subject, $onEventId)],
            $precondition === self::PRISTINE => [new IsSubjectPristine($subject)],
            $precondition === self::POPULATED => [new IsSubjectPopulated($subject)],
            default => [],
        };
        foreach ($conditions as $condition) {
            $preconditions[] = new IsEventQlQueryTrue('FROM e IN events WHERE e.id AS INT > ' . $condition->position . ' AND (' . $condition->boundary::eventQl($condition->keys) . ') PROJECT INTO COUNT() == 0');
        }

        try {
            // each event as the client serializes it for the store
            $serialized = array_map(static fn (EventCandidate $c): string => (string) json_encode($c), $candidates);
            Telemetry::write('eventsourcingdb', $serialized, fn () => $this->client->writeEvents($candidates, $preconditions));
        } catch (\RuntimeException $e) {
            self::outOfReach($e);
            if (self::refusesSubject($e)) {
                throw new MalformedSubject($subject, $e);
            }
            // a failed precondition is a lost race; a schema conflict is the store's refusal of the events, which no retry gets past
            if ($e->getCode() !== 409 || self::classify($e) !== Failure::TRANSIENT) {
                throw $e;
            }
            // the store's 409 does not say which precondition failed: a pristine one whose subject has events did
            if ($precondition === self::PRISTINE && $onEventId === null && $this->hasEvents($subject)) {
                throw new SubjectNotPristine($subject, $e);
            }

            throw new ConcurrencyViolation($subject, $e);
        }
    }

    /**
     * The store's own reading of its errors (1002 section 14): a 409 by the kind its body names, `state
     * conflict` a lost race and any other a refusal, never by the status alone; a refused token is a
     * misconfiguration, as is a host that does not resolve before boot. Null for what it does not know.
     */
    public static function classify(\Throwable $error, bool $booted = true): ?FailureKind
    {
        if ($error->getCode() === 409) {
            $body = (string) preg_replace('/^Failed to write events, /', '', $error->getMessage());

            return preg_match('/^\s*state conflict:/i', $body) === 1 ? Failure::TRANSIENT : Failure::REFUSAL;
        }
        if (Failure::isConfiguration($error, !$booted)) {
            return Failure::MISCONFIGURED;
        }

        return self::isTransportOutage($error) || Failure::isTransient($error) ? Failure::TRANSIENT : null;
    }

    /** How the client library reports a transfer that failed in cURL, followed by cURL's own text. */
    private const TRANSFER_FAILED = 'Internal HttpClient: cURL handle execution failed with error: ';

    /** cURL's texts for a failed TLS handshake, certificate or version, and for a reply that breaks HTTP; a peer closing an established TLS link is not among them. */
    private const COUNTED_TRANSFER = '/SSL_connect|handshake|certificate|wrong version number|unsupported protocol|tlsv1 alert|no alternative certificate|Weird server reply|HTTP\/[23]|URL using bad|malformed|Unrecognized content encoding/i';

    /** A transfer that failed in the transport (refused, reset, closed, a body cut short), judged by what failed. */
    public static function isTransportOutage(\Throwable $error): bool
    {
        $message = Failure::message($error);

        return str_starts_with($message, self::TRANSFER_FAILED) && preg_match(self::COUNTED_TRANSFER, substr($message, strlen(self::TRANSFER_FAILED))) !== 1;
    }

    /** Whether the subject holds events of the command this causation sent. */
    public function causedBy(string $subject, string $causation): bool
    {
        foreach ($this->load($subject) as $event) {
            if ($event->causationId === $causation) {
                return true;
            }
        }

        return false;
    }

    public function hasEvents(string $subject): bool
    {
        foreach ($this->load($subject) as $event) {
            return true;
        }

        return false;
    }

    /**
     * A store that answers 5xx or 429 is out of reach for now, as a lost connection: the family retries it.
     * So is an answer the client library turns down before its status, for a missing store header or a
     * foreign content type (a proxy's HTML 502 or 503): after the probe the store is known, and neither
     * makes a configuration error.
     */
    private static function outOfReach(\RuntimeException|\InvalidArgumentException $e): void
    {
        $foreign = in_array($e->getMessage(), ['Server Header is empty.', 'Server must be EventSourcingDB.'], true)
            || str_starts_with($e->getMessage(), 'Internal HttpClient: got Content-Type');
        if ($e->getCode() >= 500 && $e->getCode() < 600 || $e->getCode() === 429 || $foreign || self::isTransportOutage($e)) {
            throw new TransientFailure('EventSourcingDB is out of reach for now: ' . $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private static function call(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            self::outOfReach($e);

            throw $e;
        }
    }

    /** The store's 400 for a subject it cannot hold; any other failure stays an error. */
    public static function refusesSubject(\RuntimeException $e): bool
    {
        return $e->getCode() === 400 && str_contains($e->getMessage(), 'subject is malformed');
    }

    /** The id of the newest event in the store, or -1 when it is empty (the 0007 read position). */
    public function position(): int
    {

        return $this->head();
    }

    /** The newest event's id, -1 for an empty store: where a subscription that starts at the end begins. */
    public function head(): int
    {
        return self::call(function (): int {
            $options = new ReadEventsOptions(recursive: true, order: Order::ANTICHRONOLOGICAL);
            foreach ($this->client->readEvents('/', $options) as $event) {
                return (int) $event->id;
            }

            return -1;
        });
    }

    /**
     * The stored events of one 0007 boundary instance, oldest first.
     *
     * @param class-string $boundary
     * @param array<string, mixed> $keys
     * @return list<StoredEvent>
     */
    public function query(string $boundary, array $keys): array
    {
        $events = self::call(function () use ($boundary, $keys): array {
            $events = [];
            foreach ($this->client->runEventQlQuery('FROM e IN events WHERE ' . $boundary::eventQl($keys) . ' PROJECT INTO e') as $row) {
                $events[] = StoredEvent::fromArray((array) $row);
            }

            return $events;
        });
        usort($events, static fn (StoredEvent $a, StoredEvent $b): int => (int) $a->id <=> (int) $b->id);

        return $events;
    }

    /** @return \Generator<int, StoredEvent> */
    public function load(string $subject): \Generator
    {
        try {
            foreach ($this->client->readEvents($subject, new ReadEventsOptions()) as $event) {
                yield StoredEvent::fromArray(self::row($event));
            }
        } catch (\RuntimeException $e) {
            self::outOfReach($e);

            throw self::refusesSubject($e) ? new MalformedSubject($subject, $e) : $e;
        }
    }

    /**
     * The events after a position across every subject, oldest first, at most $limit.
     *
     * @return list<array<string, mixed>> CloudEvents in the shape the stream hands over
     */
    public function after(int $position, int $limit, string $root = '/'): array
    {
        // event ids are dense from 0, so the upper bound reads at most one batch, to its end
        $options = new ReadEventsOptions(
            recursive: true,
            lowerBound: $position < 0 ? null : new Bound((string) $position, BoundType::EXCLUSIVE),
            upperBound: new Bound((string) ($position + $limit), BoundType::INCLUSIVE),
        );
        return self::call(function () use ($root, $options): array {
            $out = [];
            foreach ($this->reader->readEvents($root, $options) as $event) {
                $out[] = self::row($event);
            }

            return $out;
        });
    }

    /** This store announces nothing to a reader, so an idle one looks again soon. */
    public function wait(int $milliseconds): void
    {
        usleep(min($milliseconds, 50) * 1000);
    }

    /** A real authenticated call: a refused token, or an answer that is not the store's, is a configuration error the role exits on (D4). */
    public function probe(): void
    {
        $this->connection->verify();
    }

    /** Where a cursor stood under an older generator: this store kept none of its own. */
    public function formerPosition(string $table, string $keyColumn, string $key): ?int
    {
        return null;
    }

    /** Every call opens its own request: nothing stays open between calls. */
    public function close(): void
    {
    }

    /**
     * For /health: a real authenticated call, started now and judged later, so it runs beside the read
     * store's; it gives up at the deadline counted from the start.
     *
     * @return \Closure(): bool
     */
    public function startPing(int $deadlineMs): \Closure
    {
        return $this->connection->startAnswer($deadlineMs);
    }

    /**
     * Nothing to set up: the store keeps its own schema and reads a boundary's instance by EventQL.
     *
     * @param list<string> $consulted
     */
    public function setup(array $consulted = []): void
    {
    }

    /**
     * Newest events first, mapped to the uniform 0004 dev row shape.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        // newest first, closed after the page: a long history is never read to show it
        return self::call(function () use ($limit): array {
            $rows = [];
            $options = new ReadEventsOptions(recursive: true, order: Order::ANTICHRONOLOGICAL);
            foreach ($this->client->readEvents('/', $options) as $event) {
                $rows[] = DevRow::of(StoredEvent::fromArray(self::row($event)));
                if (count($rows) >= $limit) {
                    break;
                }
            }

            return $rows;
        });
    }

    /** @return array<string, mixed> */
    private static function row(CloudEvent $event): array
    {
        return ['id' => $event->id, 'subject' => $event->subject, 'type' => $event->type, 'time' => $event->time->format('Y-m-d\TH:i:s.uP'), 'data' => $event->data];
    }
}
