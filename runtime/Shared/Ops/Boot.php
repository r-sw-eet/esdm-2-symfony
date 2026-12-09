<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Subscription\Failure;

/**
 * The boot probes (family rule D4): every store is reached with the role's own credential before it
 * serves or reads. A configuration error (a refused credential, a missing database or table, a host
 * that does not resolve) ends the role at once with exit 78; a store that is only not up yet is
 * waited for with the failure rule's pace, as long as it takes. Any other failure would come again for ever, so the
 * third one of a step ends the role with exit 1.
 */
final class Boot
{
    /** The exit code of a role that cannot start on its configuration. */
    public const MISCONFIGURED = 78;

    /** The exit code of a role that fails for a reason that is neither an outage nor its configuration. */
    public const FAILED = 1;

    /**
     * A store on an existing volume may let an empty password in, so the app refuses it.
     *
     * @throws BootRefused
     */
    public static function needPassword(string $setting): void
    {
        if (parse_url((string) getenv($setting), PHP_URL_PASS) === '') {
            throw new BootRefused(sprintf('configuration error: eventStore: %s has an empty password', $setting), self::MISCONFIGURED);
        }
    }

    /**
     * @param array<string, \Closure(): void> $probes a real call per step, by name
     * @param (\Closure(string): void)|null $log
     * @throws BootRefused with the exit code as its code
     */
    public static function probe(array $probes, ?\Closure $log = null, ?\Closure $sleep = null): void
    {
        $sleep ??= static fn (int $ms) => usleep($ms * 1000);
        foreach ($probes as $step => $probe) {
            $failures = 0;
            for ($attempt = 1; ; $attempt++) {
                try {
                    $probe();
                    break;
                } catch (\Throwable $e) {
                    if (Failure::isMisconfigured($e) || Failure::isUnresolvedHost($e)) {
                        throw new BootRefused(sprintf('configuration error: %s: %s', $step, Failure::describe($e)), self::MISCONFIGURED, $e);
                    }
                    if (!Failure::isTransient($e) && ++$failures >= Failure::DETERMINISTIC_ATTEMPTS) {
                        throw new BootRefused(sprintf('boot failed: %s: %s', $step, Failure::describe($e)), self::FAILED, $e);
                    }
                    if ($log !== null) {
                        $log(sprintf('Waiting for %s (%d): %s', $step, $attempt, Failure::describe($e)));
                    }
                    $sleep(Failure::delay($attempt));
                }
            }
        }
    }
}
