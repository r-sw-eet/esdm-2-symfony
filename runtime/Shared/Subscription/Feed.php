<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

use App\Shared\EventStore\EventStore;
use App\Shared\EventStore\EventStream;
use App\Shared\Ops\LifeSign;

/** Reads the event store for the runner in a process of its own, so a read that waits holds up nothing. */
final class Feed
{
    /** Events one feed read takes at most (1001 M8). */
    public const PAGE = 100;

    /** A page ends with the event that brings its payloads past this size. */
    public const PAGE_BYTES = 8_388_608;

    public const OTHER_STORE = 'the event store is not the one this read store has read';

    /** How often a waiting read looks whether the runner asks for another place of the log. */
    private const SLICE_MS = 100;

    /** Where the open stream stands; a page read beside it does not move it. */
    private ?int $streamAfter = null;
    private ?string $subject = null;
    private bool $told = false;
    /** @var array<string, true> the subscriptions whose cursor was compared since the stream opened */
    private array $proven = [];

    public function __construct(private readonly EventStore $store, private readonly EventStream $stream)
    {
    }

    /**
     * The cursors that do not come from this event store: one lies above its head, or the event it passed last has
     * another hash there or is missing. An event is found by the id in `last`, since an older release moves the
     * position alone.
     *
     * @param array<string, array<string, mixed>> $cursors `{position, last}` by subscription, as stored
     * @return array<string, string> the text by subscription
     */
    public static function compare(EventStore $store, array $cursors): array
    {
        $cursors = array_filter(array_map(Registry::cursor(...), $cursors), static fn (array $c): bool => $c['position'] !== null || $c['last'] !== null);
        if ($cursors === []) {
            return [];
        }
        $head = $store->newest();
        $hashes = $store->hashes(array_values(array_unique(array_filter(array_map(static fn (array $c): ?string => $c['last']['id'] ?? null, $cursors), is_string(...)))));
        $wrong = [];
        foreach ($cursors as $id => ['position' => $position, 'last' => $last]) {
            if ($position !== null && $position > $head) {
                $wrong[$id] = sprintf('%s: the cursor is %d, the newest event %d', self::OTHER_STORE, $position, $head);
            } elseif ($last !== null && ($hashes[$last['id']] ?? null) !== $last['hash']) {
                $wrong[$id] = sprintf('%s: event %s is another one or missing', self::OTHER_STORE, $last['id']);
            }
        }

        return $wrong;
    }

    /**
     * Answers each request `{after, subject, cursors}` with `{after, subject, last, events}`, with `{after, kind, text}` or with
     * `{refused}`, the cursors this store does not fit; a later request replaces one that still waits. `{connected}`
     * tells that the store answers.
     *
     * @param resource $runner
     */
    public function serve($runner): void
    {
        $buffer = '';
        $request = null;
        while (true) {
            LifeSign::give(LifeSign::FEED);
            $next = Pool::receive($runner, $buffer, $request === null ? 1.0 : 0.0);
            $request = $next ?? $request;
            if ($request === null) {
                continue;
            }
            try {
                $cursors = (array) $request['cursors'];
                $refused = $this->prove($cursors);
                $events = $refused === [] ? $this->read((int) $request['after'], (string) $request['subject'], $cursors, $refused, $runner) : [];
                $refused = $refused === [] ? $this->above($cursors) : $refused;
                if ($refused !== []) {
                    $this->reset();
                    Pool::send($runner, ['refused' => $refused]);
                    $request = null;
                    continue;
                }
                if ($events === []) {
                    continue;
                }
                Pool::send($runner, ['after' => $request['after'], 'subject' => $request['subject'], 'last' => (int) $events[count($events) - 1]['id'], 'events' => $events]);
            } catch (\Throwable $e) {
                $this->reset();
                [$kind, $text] = Failure::reading($e);
                Pool::send($runner, ['after' => $request['after'], 'kind' => $kind, 'text' => $text]);
            }
            $request = null;
        }
    }

    private function reset(): void
    {
        $this->stream->close();
        $this->subject = null;
        $this->proven = [];
    }

    /**
     * @param array<string, array<string, mixed>> $cursors
     * @return array<string, string>
     */
    private function prove(array $cursors): array
    {
        $wrong = self::compare($this->store, array_diff_key($cursors, $this->proven));
        $this->proven = array_fill_keys(array_keys(array_diff_key($cursors, $wrong)), true);

        return $wrong;
    }

    /**
     * A store may be restored between two pages; where a page tells its newest event, the cursors are compared with it.
     *
     * @param array<string, array<string, mixed>> $cursors
     * @return array<string, string>
     */
    private function above(array $cursors): array
    {
        $head = $this->store->pageHead();

        return $head === null ? [] : array_map(
            static fn (array $c): string => sprintf('%s: the cursor is %d, the newest event %d', self::OTHER_STORE, $c['position'], $head),
            array_filter($cursors, static fn (array $c): bool => ($c['position'] ?? -1) > $head),
        );
    }

    /**
     * @param array<string, array<string, mixed>> $cursors
     * @param array<string, string> $refused
     * @param resource $runner
     * @return list<array<string, mixed>>
     */
    private function read(int $after, string $subject, array $cursors, array &$refused, $runner): array
    {
        if ($this->subject !== $subject || $this->streamAfter !== $after) {
            // a subscription behind the others reads its page beside the open stream
            $events = $this->store->after($after, self::PAGE, $subject);
            if ($events !== []) {
                return $events;
            }
            $this->proven = [];
            $refused = $this->prove($cursors);
            if ($refused !== []) {
                return [];
            }
            $this->stream->observe($subject, $after);
            [$this->subject, $this->streamAfter, $this->told] = [$subject, $after, false];
        }
        $events = $this->stream->take(self::PAGE, self::SLICE_MS);
        if ($events !== []) {
            $this->streamAfter = (int) $events[count($events) - 1]['id'];
        }
        if ($events === [] && !$this->told && $this->stream->answers()) {
            $this->told = true;
            Pool::send($runner, ['connected' => true]);
        }

        return $events;
    }
}
