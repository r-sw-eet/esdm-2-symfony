<?php

declare(strict_types=1);

namespace Esdm\Generator\Tests\Adapter;

/**
 * Stand-ins for the EventSourcingDB client classes the emitted EventStore uses: the real client is
 * final and needs a server. The client keeps events in memory and checks the write preconditions
 * as the store does; `$fail` makes every call throw instead. EventQL is read only as far as a
 * boundary selector goes: `e.id AS INT > n`, and clauses of `==` comparisons joined by OR.
 */
final class EsdbStandIn
{
    public static function define(): void
    {
        if (class_exists('Thenativeweb\\Eventsourcingdb\\Client', false)) {
            return;
        }
        eval(<<<'PHP'
            namespace Thenativeweb\Eventsourcingdb;

            final class Client
            {
                public static ?\RuntimeException $fail = null;
                /** @var list<CloudEvent> */
                public static array $events = [];
                /** runs once, right before the next write checks its preconditions: another writer */
                public static ?\Closure $beforeWrite = null;
                /** runs once, right after the next write is in: an answer that never reaches the writer */
                public static ?\Closure $afterWrite = null;
                /** @var (\Closure(array): void)|null runs before every write and may refuse it */
                public static ?\Closure $refuse = null;
                /** round trips: write requests, and reads of one subject */
                public static int $writes = 0;
                public static int $reads = 0;

                public static function reset(): void
                {
                    self::$fail = null;
                    self::$events = [];
                    self::$beforeWrite = null;
                    self::$afterWrite = null;
                    self::$refuse = null;
                    self::$writes = 0;
                    self::$reads = 0;
                }

                public function ping(): void
                {
                    if (self::$fail !== null) {
                        throw self::$fail;
                    }
                }

                public function readEvents(string $subject, ReadEventsOptions $options): iterable
                {
                    if (self::$fail !== null) {
                        throw self::$fail;
                    }
                    self::$reads++;
                    self::refuseMalformed($subject, 'read');
                    // the root read is the 0007 position read: newest first
                    foreach ($subject === '/' ? array_reverse(self::$events) : self::$events as $event) {
                        if ($subject === '/' || $event->subject === $subject) {
                            yield $event;
                        }
                    }
                }

                /** EventSourcingDB 1.3.0 takes a subject of `/`-separated segments of ASCII letters, digits, `_` and `-` only. */
                private static function refuseMalformed(string $subject, string $verb): void
                {
                    if ($subject !== '/' && preg_match('#^(/[A-Za-z0-9_-]+)+$#', $subject) !== 1) {
                        throw new \RuntimeException('Failed to ' . $verb . " events, subject is malformed: expected a slash-separated path such as '/books/42'\n", 400);
                    }
                }

                /** @return list<CloudEvent> the events an EventQL selector matches */
                public static function matching(string $query): array
                {
                    $after = preg_match('/e\.id AS INT > (-?\d+)/', $query, $m) === 1 ? (int) $m[1] : -1;
                    $clauses = [];
                    foreach (explode(' OR ', $query) as $part) {
                        preg_match_all('/e\.(type|data\.payload\.(\w+)) == ("(?:[^"]*)"|-?\d+)/', $part, $all, PREG_SET_ORDER);
                        $clauses[] = $all;
                    }

                    return array_values(array_filter(self::$events, static function (CloudEvent $e) use ($after, $clauses): bool {
                        if ((int) $e->id <= $after) {
                            return false;
                        }
                        foreach ($clauses as $clause) {
                            $holds = true;
                            foreach ($clause as [, $field, $key, $literal]) {
                                $actual = $field === 'type' ? $e->type : ($e->data['payload'][$key] ?? null);
                                $holds = $holds && $actual === json_decode($literal);
                            }
                            if ($holds) {
                                return true;
                            }
                        }

                        return false;
                    }));
                }

                public function runEventQlQuery(string $query): iterable
                {
                    foreach (self::matching($query) as $e) {
                        yield ['id' => $e->id, 'subject' => $e->subject, 'type' => $e->type, 'data' => $e->data, 'time' => $e->time->format(DATE_ATOM)];
                    }
                }

                public function writeEvents(array $events, array $preconditions = []): array
                {
                    if (self::$fail !== null) {
                        throw self::$fail;
                    }
                    self::$writes++;
                    if (self::$refuse !== null) {
                        (self::$refuse)($events);
                    }
                    if (self::$beforeWrite !== null) {
                        $other = self::$beforeWrite;
                        self::$beforeWrite = null;
                        $other($events);
                    }
                    foreach ($preconditions as $p) {
                        $on = array_values(array_filter(self::$events, static fn (CloudEvent $e): bool => $e->subject === ($p->subject ?? null)));
                        $holds = match (true) {
                            $p instanceof IsSubjectPristine => $on === [],
                            $p instanceof IsSubjectPopulated => $on !== [],
                            $p instanceof IsSubjectOnEventId => $on !== [] && end($on)->id === $p->eventId,
                            $p instanceof IsEventQlQueryTrue => self::matching($p->query) === [],
                            default => true,
                        };
                        if (!$holds) {
                            throw new \RuntimeException('Failed to write events, state conflict: a precondition failed', 409);
                        }
                    }
                    foreach ($events as $candidate) {
                        self::refuseMalformed($candidate->subject, 'write');
                    }
                    foreach ($events as $candidate) {
                        self::$events[] = new CloudEvent((string) count(self::$events), $candidate->subject, $candidate->type, $candidate->data, new \DateTimeImmutable());
                    }
                    if (self::$afterWrite !== null) {
                        $lost = self::$afterWrite;
                        self::$afterWrite = null;
                        $lost();
                    }

                    return [];
                }
            }

            final class CloudEvent
            {
                public function __construct(
                    public readonly string $id,
                    public readonly string $subject,
                    public readonly string $type,
                    public readonly array $data,
                    public readonly \DateTimeImmutable $time,
                ) {
                }
            }

            final class EventCandidate
            {
                public function __construct(public readonly string $source, public readonly string $subject, public readonly string $type, public readonly array $data)
                {
                }
            }

            enum Order: string { case CHRONOLOGICAL = 'chronological'; case ANTICHRONOLOGICAL = 'antichronological'; }
            enum BoundType: string { case INCLUSIVE = 'inclusive'; case EXCLUSIVE = 'exclusive'; }
            final class Bound { public function __construct(public readonly string $id, public readonly BoundType $type) {} }
            final class ReadEventsOptions { public function __construct(mixed ...$any) {} }
            final class IsSubjectPristine { public function __construct(public readonly string $subject) {} }
            final class IsSubjectPopulated { public function __construct(public readonly string $subject) {} }
            final class IsSubjectOnEventId { public function __construct(public readonly string $subject, public readonly string $eventId) {} }
            final class IsEventQlQueryTrue { public function __construct(public readonly string $query) {} }
            PHP);
    }

    /**
     * Loads one emitted file of an app into a namespace of its own: `App\` becomes `$prefix\`.
     *
     * @param array<string, string> $files
     */
    public static function load(array $files, string $prefix, string $path): void
    {
        $relative = substr($path, strlen('src/'), -strlen('.php'));
        $namespace = $prefix . '\\' . str_replace('/', '\\', dirname($relative));
        $source = str_replace('App\\', $prefix . '\\', $files[$path]);
        // the causation, failure and telemetry classes are runtime PHP under App\, one copy for every emitted app loaded here
        $source = (string) preg_replace('/' . preg_quote($prefix, '/') . '\\\\Shared\\\\Subscription\\\\(Causation|FailureKind|Failure|TransientFailure)\b/', 'App\\\\Shared\\\\Subscription\\\\$1', $source);
        $source = str_replace($prefix . '\\Shared\\Ops\\Telemetry', 'App\\Shared\\Ops\\Telemetry', $source);
        \Esdm\Generator\Tests\Extensions\Fixtures::load($source, $namespace, basename($relative));
    }
}
