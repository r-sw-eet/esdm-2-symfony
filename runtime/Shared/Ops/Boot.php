<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Subscription\Failure;
use App\Shared\Subscription\FailureKind;

/**
 * The boot probes (family rule D4): every store is reached with the role's own credential before it
 * serves or reads. A configuration error (a refused credential, a missing database or table, a host
 * that does not resolve) ends the role at once with exit 78; a store that is only not up yet is
 * waited for with the failure rule's pace, as long as it takes.
 */
final class Boot
{
    /** The exit code of a role that cannot start on its configuration. */
    public const MISCONFIGURED = 78;

    /**
     * @param array<string, \Closure(): void> $probes a real call per store, by name
     * @param (\Closure(string): void)|null $log
     * @param (\Closure(\Throwable, bool): ?FailureKind)|null $classify the store's own reading of its errors, before the family's
     * @throws BootRefused
     */
    public static function probe(array $probes, ?\Closure $log = null, ?\Closure $sleep = null, ?\Closure $classify = null): void
    {
        $sleep ??= static fn (int $ms) => usleep($ms * 1000);
        foreach ($probes as $store => $probe) {
            for ($attempt = 1; ; $attempt++) {
                try {
                    $probe();
                    break;
                } catch (\Throwable $e) {
                    $verdict = ($classify === null ? null : $classify($e, false)) ?? Failure::classify($e, false);
                    if ($verdict === Failure::MISCONFIGURED) {
                        throw new BootRefused(sprintf('configuration error: %s: %s', $store, Failure::describe($e)), 0, $e);
                    }
                    if ($log !== null) {
                        $log(sprintf('Waiting for %s (%d): %s', $store, $attempt, Failure::describe($e)));
                    }
                    $sleep(Failure::delayMs($attempt));
                }
            }
        }
    }
}
