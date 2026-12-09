<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Subscription\SubscriptionState;
use App\Shared\Subscription\Failure;
use App\Shared\Subscription\Registry;

/**
 * The one health answer (family rule D10), built from the stored statuses only, so the api and the
 * repair CLI say the same while the worker is down.
 */
final class Health
{
    /** How long /health and /health/subscriptions wait on each store before they read it as down. */
    public const DEADLINE_MS = 2000;

    /**
     * @param array<string, string> $stores e.g. eventStore and readStore, each OK or ERROR
     * @param list<array<string, mixed>>|null $subscriptions the stored statuses, null when the read store cannot say
     * @param list<array<string, mixed>>|null $processes the halted instances, null when the read store cannot say
     * @param list<array{id: string, since: string, error: string}>|null $worker the worker when it is silent, null when the read store cannot say
     * @return array<string, mixed>
     */
    public static function report(array $stores, ?array $subscriptions, ?array $processes, ?array $worker, ?float $nowMs = null): array
    {
        $nowMs ??= microtime(true) * 1000;
        $halted = [];
        foreach ($subscriptions ?? [] as $status) {
            if ($status['state'] === SubscriptionState::Halted->value) {
                $halted[] = self::entry($status);
            }
        }
        $degraded = Registry::degraded($subscriptions ?? [], $nowMs);

        return [
            'timestamp' => Failure::now(),
            'status' => [
                'httpApi' => 'OK',
                ...$stores,
                'subscriptions' => match (true) {
                    $subscriptions === null => 'ERROR',
                    $halted !== [] => 'HALTED',
                    $degraded !== [] => 'DEGRADED',
                    default => 'OK',
                },
                'processes' => match (true) {
                    $processes === null => 'ERROR',
                    $processes === [] => 'OK',
                    default => 'HALTED',
                },
                'worker' => match ($worker) {
                    null => 'ERROR',
                    [] => 'OK',
                    default => 'DEGRADED',
                },
            ],
            'haltedSubscriptions' => $halted,
            'haltedProcesses' => $processes ?? [],
            'degraded' => [...$worker ?? [], ...$degraded],
        ];
    }

    /**
     * A status as /health/subscriptions lists it, every entry in one key order.
     *
     * @param array<string, mixed> $status
     * @return array{id: string, state: string, event: array{id: string, type: string}|null, error: string|null, attempts: int, since: string|null}
     */
    public static function entry(array $status): array
    {
        $event = is_array($status['event'] ?? null) ? ['id' => (string) $status['event']['id'], 'type' => (string) $status['event']['type']] : null;

        return [
            'id' => (string) $status['id'],
            'state' => (string) $status['state'],
            'event' => $event,
            'error' => isset($status['error']) ? (string) $status['error'] : null,
            'attempts' => (int) ($status['attempts'] ?? 0),
            'since' => isset($status['since']) ? (string) $status['since'] : null,
        ];
    }
}
