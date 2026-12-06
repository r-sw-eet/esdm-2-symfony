<?php

declare(strict_types=1);

namespace App\Shared\External;

use App\Shared\Process\EventFeed;
use App\Shared\Subscription\Budget;
use App\Shared\Subscription\Claims;
use App\Shared\Subscription\Cursors;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureRule;

/**
 * Runs the outbound handlers after the commit: each is a subscription that reads the one feed from its
 * durable cursor under the failure rule (attempts, a halt after 3, /health, the repair CLI). Every call
 * carries the event's causation id as its idempotency key, so a call made again after a crash is one
 * the receiver can recognise (0010 §2).
 */
final class HandlerRunner
{
    private readonly FailureRule $rule;

    /** @param list<HandlerDefinition> $handlers */
    public function __construct(
        private readonly EventFeed $feed,
        private readonly array $handlers,
        private readonly Cursors&Claims $cursors,
        private readonly \Closure $log,
        ?FailureRule $rule = null,
    ) {
        $this->rule = $rule ?? new FailureRule();
    }

    public static function subscriptionId(HandlerDefinition $handler): string
    {
        return Failure::subscriptionId('handler', $handler->name());
    }

    /** A handler deployed into a running system starts at the feed's end, like a process manager. */
    public function start(): void
    {
        foreach ($this->handlers as $handler) {
            $id = self::subscriptionId($handler);
            $this->rule->register($id);
            $this->cursors->ensure($id, $this->feed->end());
        }
    }

    public function tick(): int
    {
        $work = 0;
        foreach ($this->handlers as $handler) {
            $id = self::subscriptionId($handler);
            if ($this->rule->isHalted($id) && !$this->rule->repaired($id)) {
                continue;
            }
            if (!$this->rule->ready($id)) {
                continue;
            }
            $position = (int) ($this->cursors->position($id) ?? -1);
            // the read is a step under the failure rule, like the events it brings
            $events = [];
            $read = $this->rule->readOrHalt($id, (string) $position, function () use (&$events, $position): void {
                $events = $this->feed->after($position, Budget::READ_AHEAD);
            });
            if ($read !== FailureRule::DONE) {
                continue;
            }
            $moved = $position;
            foreach ($events as $event) {
                if (in_array($event->type, $handler->types(), true)) {
                    $atMostOnce = $handler->deliversAtMostOnce();
                    if ($atMostOnce && $this->cursors->claimed($id) === $event->position) {
                        // under way at a crash: sent again with the same key, so the provider drops a repeat
                        ($this->log)(sprintf('handler %s: event %d was under way at a restart, sent again with its key', $handler->name(), $event->position));
                    } elseif ($atMostOnce) {
                        $this->cursors->claim($id, $event->position);
                    }
                    $outcome = $this->rule->attempt($id, (string) $event->position, $event->type, static function () use ($handler, $event, $id): void {
                        ExternalCall::during($id, (string) $event->position, static fn () => $handler->handle($event->decoded()->data));
                    });
                    if ($atMostOnce) {
                        // a call that failed delivered nothing; one that passed is behind the cursor below
                        if ($outcome === FailureRule::DONE) {
                            $this->cursors->advance($id, $event->position);
                        }
                        $this->cursors->unclaim($id);
                    }
                    if ($outcome !== FailureRule::DONE) {
                        ($this->log)(sprintf('handler %s: event %d %s', $handler->name(), $event->position, $outcome === FailureRule::HALTED ? 'halted the handler' : 'is retried'));
                        break;
                    }
                    // one durable step per delivered event, so a crash repeats at most the call in flight, with its key
                    $this->cursors->advance($id, $event->position);
                }
                $moved = $event->position;
                $work++;
            }
            if ($moved > $position) {
                $this->rule->attempt($id, (string) $moved, 'cursor', fn () => $this->cursors->advance($id, $moved));
            }
        }

        return $work;
    }
}
