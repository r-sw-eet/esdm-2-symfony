<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * What the runner knows of the trouble of its subscriptions, kept in the read store so the api, the worker and the
 * ops CLI read the same answer (1002 sections 3 and 12). A count or a halt is written until the store takes it;
 * the runner goes on meanwhile and asks owes() before it tries that subscription's event again.
 */
final class Registry
{
    /** A subscription that has been retrying this long shows as DEGRADED (1002 section 10). */
    public const DEGRADED_AFTER_MS = 300_000;

    /** The type a failed read of the feed is shown with; its id is the cursor it reads after. */
    public const READ_AFTER = 'read-after';

    /** @var array<string, array{failures: array<string, int>, troubles: array<string, array<string, mixed>>, shown: ?string, halted: bool, leftRetrying: bool}> */
    private array $memory = [];

    /** @var array<string, list<\Closure(): mixed>> the writes still owed to the store, in order; a closure one returns runs once it is stored */
    private array $owed = [];

    /** @var array<string, array{tries: int, at: float}> */
    private array $pauses = [];

    /** @param \Closure(string, string): void $log level and line */
    public function __construct(private readonly MongoSubscriptions $store, private readonly \Closure $log)
    {
    }

    /** @return array{id: string, type: string} */
    public static function readAfter(?int $cursor): array
    {
        return ['id' => $cursor === null ? 'start' : (string) $cursor, 'type' => self::READ_AFTER];
    }

    /**
     * Loads what the store keeps of a subscription: its halt, its counts, its cursor and the skipped events.
     *
     * @return array{halted: bool, position: ?int, last: array{id: string, hash: string}|null, skipped: list<string>}
     */
    public function register(string $id): array
    {
        $doc = $this->store->find($id);
        $failures = array_map(intval(...), (array) ($doc['failures'] ?? []));
        // a document of an older release counted in `attempts` only
        if (!isset($doc['failures']) && ($doc['state'] ?? null) === 'retrying' && (int) ($doc['attempts'] ?? 0) > 0 && isset($doc['event_id'])) {
            $failures[self::key(['id' => (string) $doc['event_id'], 'type' => (string) ($doc['event_type'] ?? '')])] = (int) $doc['attempts'];
        }
        $halted = ($doc['state'] ?? null) === SubscriptionState::Halted->value;
        $this->memory[$id] = ['leftRetrying' => ($doc['state'] ?? null) === SubscriptionState::Retrying->value, 'failures' => $failures, 'halted' => $halted] + self::blank();

        return ['halted' => $halted, 'skipped' => array_map(strval(...), array_values((array) ($doc['skipped'] ?? [])))] + self::cursor($doc);
    }

    /**
     * The cursor of a stored document, and the event by whose hash its event store is known.
     *
     * @param array<string, mixed>|null $doc
     * @return array{position: ?int, last: array{id: string, hash: string}|null}
     */
    public static function cursor(?array $doc): array
    {
        // an older release stored -1 for "before the first event"
        $position = $doc['position'] ?? null;
        $last = $doc['last'] ?? null;

        return [
            'position' => $position === null || $position < 0 ? null : (int) $position,
            'last' => isset($last['id'], $last['hash']) ? ['id' => (string) $last['id'], 'hash' => (string) $last['hash']] : null,
        ];
    }

    public function forget(string $id): void
    {
        unset($this->memory[$id], $this->owed[$id], $this->pauses[$id]);
    }

    /** @param array{id: string, type: string} $event */
    public function failuresOf(string $id, array $event): int
    {
        return $this->memory[$id]['failures'][self::key($event)] ?? 0;
    }

    /** True when the event shows a failure or a standstill, or has a count, which passed() has to clear. */
    public function isTroubled(string $id, array $event): bool
    {
        return isset($this->memory[$id]['troubles'][self::key($event)]) || $this->failuresOf($id, $event) > 0;
    }

    /** True when nothing fails, stands still or is left to clear. */
    public function isRunning(string $id): bool
    {
        return !$this->memory[$id]['halted'] && !$this->memory[$id]['leftRetrying'] && $this->memory[$id]['troubles'] === [];
    }

    /** True while a write of the subscription is not stored yet. */
    public function owes(string $id): bool
    {
        return ($this->owed[$id] ?? []) !== [];
    }

    /** Tries the owed writes again, each subscription in order; the time of the next try, or null. */
    public function settle(): ?float
    {
        $next = null;
        foreach (array_keys($this->owed) as $id) {
            $this->settleOne($id);
            if ($this->owes($id)) {
                $next = min($next ?? INF, $this->pauses[$id]['at'] ?? 0.0);
            }
        }

        return $next;
    }

    /** An event without an answer since `$since`: shown like a retry until it passes or fails, never counted. */
    public function standstill(string $id, array $event, string $text, float $since): void
    {
        $before = $this->memory[$id]['troubles'][self::key($event)] ?? null;
        if ($before !== null && (!$before['still'] || $this->memory[$id]['shown'] !== null)) {
            return;
        }
        if ($before === null) {
            ($this->log)('error', sprintf('Subscription %s, event %s: %s', $id, $event['id'], $text));
        }
        $this->remember($id, $event, 'retrying', $text, 0, $since);
        $this->memory[$id]['troubles'][self::key($event)]['still'] = true;
        $this->showCurrent($id);
    }

    /** A transient failure: shown as retrying, nothing counted. Best effort, since the store may be the one away. */
    public function retrying(string $id, array $event, string $text, int $attempts): void
    {
        $this->remember($id, $event, 'retrying', $text, $attempts);
        $this->showCurrent($id);
    }

    /** A counted failure: its count is stored before the next attempt, so a restart does not give fresh attempts. */
    public function failed(string $id, array $event, string $text, int $attempts): void
    {
        $this->remember($id, $event, 'retrying', $text, $attempts);
        $key = self::key($event);
        $this->memory[$id]['failures'][$key] = $attempts;
        if ($this->memory[$id]['halted']) {
            return;
        }
        $shown = $this->current($id);
        $this->memory[$id]['shown'] = self::shownKey($shown);
        $this->owe($id, fn () => $this->store->write($id, self::fields($shown) + ['failures.' . $key => $attempts]));
    }

    /** The event passed after a failure: the subscription shows the next trouble it still has, or running. */
    public function passed(string $id, array $event): void
    {
        $key = self::key($event);
        $counted = isset($this->memory[$id]['failures'][$key]);
        unset($this->memory[$id]['failures'][$key], $this->memory[$id]['troubles'][$key]);
        if ($this->memory[$id]['halted']) {
            return;
        }
        $next = $this->current($id);
        $this->memory[$id]['shown'] = self::shownKey($next);
        $this->owe($id, fn () => $this->store->write($id, self::fields($next), $counted ? ['$unset' => ['failures.' . $key => '']] : []));
    }

    /** The feed is open: a `retrying` that a stopped worker left behind ends without a new event. */
    public function connected(string $id): void
    {
        if (!$this->memory[$id]['leftRetrying']) {
            return;
        }
        $this->memory[$id]['leftRetrying'] = false;
        if ($this->memory[$id]['troubles'] === []) {
            $this->owe($id, fn () => $this->store->write($id, self::fields(null), [], ['state' => SubscriptionState::Retrying->value]));
        }
    }

    /**
     * The halt: stored before anything else happens, and kept until `ops retry` or `ops skip`; the first one stays.
     * `$then` learns whether it stands (true), or another worker is past the event and nothing halted (false). A
     * document that is gone ends the worker, and its next start makes it again.
     *
     * @param array{id: string, type: string} $event
     * @param \Closure(bool): void $then
     */
    public function halt(string $id, array $event, string $text, int $attempts, \Closure $then): void
    {
        $this->remember($id, $event, 'halted', $text, $attempts);
        $key = self::key($event);
        $this->memory[$id]['failures'][$key] = $attempts;
        $trouble = $this->memory[$id]['troubles'][$key];
        if ($this->memory[$id]['halted']) {
            $then(true);

            return;
        }
        $this->memory[$id] = ['halted' => true, 'shown' => self::shownKey($trouble)] + $this->memory[$id];
        $this->owe($id, function () use ($id, $event, $key, $trouble, $text, $attempts, $then): \Closure {
            $only = ['state' => ['$ne' => SubscriptionState::Halted->value]];
            if ($event['type'] !== self::READ_AFTER) {
                $only += ['skipped' => ['$ne' => $event['id']]] + MongoSubscriptions::before((int) $event['id']);
            }
            $written = $this->store->write($id, self::fields($trouble) + ['failures.' . $key => $attempts], [], $only);
            $doc = $written ? null : $this->store->find($id);
            if (!$written && $doc === null) {
                return static fn () => throw new \RuntimeException(sprintf('the record of subscription %s is gone, its halt at event %s cannot be stored', $id, $event['id']));
            }
            if ($written || $doc['state'] === SubscriptionState::Halted->value) {
                return function () use ($id, $event, $text, $then): void {
                    ($this->log)('critical', sprintf('Subscription %s halted at event %s (%s); ops retry %s tries it again: %s', $id, $event['id'], $event['type'], $id, $text));
                    $then(true);
                };
            }
            if ((self::cursor($doc)['position'] ?? -1) < (int) $event['id'] && !in_array($event['id'], (array) ($doc['skipped'] ?? []), true)) {
                throw new \RuntimeException(sprintf('the halt of %s at event %s was not stored', $id, $event['id']));
            }

            return function () use ($id, $event, $text, $then): void {
                ($this->log)('warning', sprintf('Subscription %s does not halt at event %s: the stored cursor is past it, by another worker: %s', $id, $event['id'], $text));
                $this->memory[$id]['halted'] = false;
                $this->passed($id, $event);
                $then(false);
            };
        });
    }

    // ---- what every role reads, and the repairs of the ops CLI

    /**
     * Every subscription of the app as the store holds it, sorted by id.
     *
     * @param list<string> $ids
     * @return list<array{id: string, state: string, event: array{id: string, type: string}|null, error: ?string, attempts: int, since: string}>
     */
    public static function statuses(MongoSubscriptions $store, array $ids): array
    {
        sort($ids, SORT_STRING);
        $docs = $store->all($ids);

        return array_map(static function (string $id) use ($docs): array {
            $doc = $docs[$id] ?? null;
            $since = (string) ($doc['since'] ?? Failure::now());
            if (($doc['state'] ?? 'running') === SubscriptionState::Running->value) {
                return ['id' => $id, 'state' => 'running', 'event' => null, 'error' => null, 'attempts' => 0, 'since' => $since];
            }

            return [
                'id' => $id,
                'state' => (string) $doc['state'],
                'event' => ['id' => (string) ($doc['event_id'] ?? ''), 'type' => (string) ($doc['event_type'] ?? '')],
                'error' => isset($doc['error']) ? (string) $doc['error'] : null,
                'attempts' => (int) ($doc['attempts'] ?? 0),
                'since' => $since,
            ];
        }, $ids);
    }

    /**
     * @param list<array<string, mixed>> $statuses
     * @return list<array{id: string, since: string, error: string}>
     */
    public static function degraded(array $statuses, ?float $nowMs = null): array
    {
        $nowMs ??= microtime(true) * 1000;
        $long = array_filter($statuses, static fn (array $s): bool => $s['state'] === SubscriptionState::Retrying->value
            && $nowMs - (float) (new \DateTimeImmutable($s['since']))->format('U.v') * 1000 > self::DEGRADED_AFTER_MS);

        return array_values(array_map(static fn (array $s): array => ['id' => $s['id'], 'since' => $s['since'], 'error' => (string) $s['error']], $long));
    }

    /**
     * ops retry: the halted event is tried again with fresh attempts; the worker resumes without a restart.
     *
     * @return array{ok: bool, event?: array{id: string, type: string}, code?: string, message?: string}
     */
    public static function retry(MongoSubscriptions $store, string $id): array
    {
        $doc = self::haltedDoc($store, $id);
        $lifted = $doc !== null && $store->write($id, self::fields(null), ['$unset' => ['failures' => '']], ['state' => SubscriptionState::Halted->value, 'event_id' => $doc['event_id'] ?? null]);

        return $lifted ? ['ok' => true, 'event' => ['id' => (string) $doc['event_id'], 'type' => (string) $doc['event_type']]] : self::notHalted($id);
    }

    /**
     * ops skip: the worker passes over the halted event and no other one; a failed read has no event to pass over.
     *
     * @return array{ok: bool, event?: array{id: string, type: string}, code?: string, message?: string}
     */
    public static function skip(MongoSubscriptions $store, string $id, string $eventId): array
    {
        $doc = self::haltedDoc($store, $id);
        if ($doc === null) {
            return self::notHalted($id);
        }
        if (($doc['event_id'] ?? null) !== $eventId || $doc['event_type'] === self::READ_AFTER || (string) (int) $eventId !== $eventId) {
            return ['ok' => false, 'code' => 'WRONG_EVENT', 'message' => sprintf('subscription %s is halted at %s %s, not at event %s', $id, $doc['event_type'] ?? '', $doc['event_id'] ?? '', $eventId)];
        }
        $more = ['$addToSet' => ['skipped' => $eventId], '$unset' => ['failures' => '']];
        if (!$store->write($id, self::fields(null), $more, ['state' => SubscriptionState::Halted->value, 'event_id' => $eventId])) {
            return self::notHalted($id);
        }

        return ['ok' => true, 'event' => ['id' => $eventId, 'type' => (string) $doc['event_type']]];
    }

    /** @return array<string, mixed>|null */
    private static function haltedDoc(MongoSubscriptions $store, string $id): ?array
    {
        $doc = $store->find($id);

        return ($doc['state'] ?? null) === SubscriptionState::Halted->value ? $doc : null;
    }

    /** @return array{ok: false, code: string, message: string} */
    private static function notHalted(string $id): array
    {
        return ['ok' => false, 'code' => 'NOT_HALTED', 'message' => sprintf('subscription %s is not halted', $id)];
    }

    /** @return array{failures: array<string, int>, troubles: array<string, array<string, mixed>>, shown: null, halted: false, leftRetrying: false} */
    private static function blank(): array
    {
        return ['failures' => [], 'troubles' => [], 'shown' => null, 'halted' => false, 'leftRetrying' => false];
    }

    /**
     * A failed read is counted apart from an event of the same number.
     *
     * @param array{id: string, type: string} $event
     */
    private static function key(array $event): string
    {
        return ($event['type'] === self::READ_AFTER ? 'read:' : '') . $event['id'];
    }

    /** @param array{id: string, type: string} $event */
    private function remember(string $id, array $event, string $state, string $text, int $attempts, ?float $since = null): void
    {
        $before = $this->memory[$id]['troubles'][self::key($event)] ?? null;
        $this->memory[$id]['troubles'][self::key($event)] = [
            'state' => $state,
            'event' => $event,
            'error' => $text,
            'attempts' => $attempts,
            'since' => ($before['state'] ?? null) === $state ? $before['since'] : Failure::now($since),
            'still' => false,
        ];
        if ($before['still'] ?? false) {
            $this->memory[$id]['shown'] = null;
        }
    }

    /** @param array<string, mixed> $trouble */
    private static function position(array $trouble): int
    {
        return is_numeric($trouble['event']['id']) ? (int) $trouble['event']['id'] : -1;
    }

    /** @return array<string, mixed>|null the oldest event still failing, whichever lane failed last */
    private function current(string $id): ?array
    {
        $oldest = null;
        foreach ($this->memory[$id]['troubles'] as $trouble) {
            if ($oldest === null || self::position($trouble) < self::position($oldest)) {
                $oldest = $trouble;
            }
        }

        return $oldest;
    }

    /** @param array<string, mixed>|null $trouble */
    private static function shownKey(?array $trouble): ?string
    {
        return $trouble === null ? null : self::key($trouble['event']) . '/' . $trouble['state'] . '/' . $trouble['attempts'];
    }

    /**
     * @param array<string, mixed>|null $trouble
     * @return array<string, mixed>
     */
    private static function fields(?array $trouble): array
    {
        return $trouble === null ? MongoSubscriptions::running() : [
            'state' => $trouble['state'],
            'event_id' => $trouble['event']['id'],
            'event_type' => $trouble['event']['type'],
            'error' => $trouble['error'],
            'attempts' => $trouble['attempts'],
            'since' => $trouble['since'],
        ];
    }

    private function showCurrent(string $id): void
    {
        $shown = $this->current($id);
        $key = self::shownKey($shown);
        if ($this->memory[$id]['halted'] || $this->owes($id) || $key === $this->memory[$id]['shown']) {
            return;
        }
        $this->memory[$id]['shown'] = $key;
        try {
            $this->store->write($id, self::fields($shown));
        } catch (\Throwable $e) {
            $this->memory[$id]['shown'] = null;
            ($this->log)('debug', sprintf('status of %s not stored: %s', $id, Failure::reading($e)[1]));
        }
    }

    /** @param \Closure(): mixed $write */
    private function owe(string $id, \Closure $write): void
    {
        $this->owed[$id][] = $write;
        $this->settleOne($id);
    }

    private function settleOne(string $id): void
    {
        while ($this->owes($id) && ($this->pauses[$id]['at'] ?? 0.0) <= microtime(true) * 1000) {
            try {
                $then = $this->owed[$id][0]();
            } catch (\Throwable $e) {
                // a lost count or halt would give the event fresh attempts, so a refused write goes on too
                $tries = ($this->pauses[$id]['tries'] ?? 0) + 1;
                $this->pauses[$id] = ['tries' => $tries, 'at' => microtime(true) * 1000 + Failure::delay($tries)];
                [$kind, $text] = Failure::reading($e);
                ($this->log)($kind === FailureKind::Transient ? 'debug' : 'error', sprintf('a failure record of %s was not stored: %s', $id, $text));

                return;
            }
            array_shift($this->owed[$id]);
            unset($this->pauses[$id]);
            if ($then instanceof \Closure) {
                $then();
            }
        }
        if (!$this->owes($id)) {
            unset($this->owed[$id]);
        }
    }
}
