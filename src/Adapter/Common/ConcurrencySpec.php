<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\Common;

/**
 * The write-side conflict answers of the family runtime contract, the same on both PHP targets:
 * a create on a subject with events is SUBJECT_NOT_PRISTINE, the third lost race CONCURRENCY_CONFLICT.
 */
final class ConcurrencySpec
{
    /** @return list<string> the body of `Shared\ConcurrencyViolation` */
    public static function concurrencyViolation(): array
    {
        return explode("\n", <<<'PHP'
            /** Another writer moved the subject while this command decided, so its write lost the race. */
            final class ConcurrencyViolation extends DomainViolation
            {
                public function __construct(
                    public readonly string $subject,
                    ?\Throwable $previous = null,
                    public readonly ?string $command = null,
                    ?string $message = null,
                ) {
                    parent::__construct($message ?? sprintf('conflicting write on "%s"', $subject), 0, $previous);
                }

                /** What did not hold goes into the log only; the caller gets the answer after the last lost race. */
                public static function broken(string $subject, string $precondition, ?\Throwable $previous = null): self
                {
                    return new self($subject, $previous, null, sprintf('conflicting write on "%s": %s', $subject, $precondition));
                }

                /** The answer after the last lost race; a client retries it. */
                public static function lostRaces(string $command, string $subject, int $attempts, ?\Throwable $previous = null): self
                {
                    return new self($subject, $previous, $command, sprintf('%s lost %d concurrent writes', $command, $attempts));
                }

                /** A jittered pause before deciding again, so racing writers do not collide in lockstep. */
                public static function pause(int $attempt): void
                {
                    usleep(($attempt * 5 + random_int(0, 9)) * 1000);
                }

                public function errorCode(): string
                {
                    return 'CONCURRENCY_CONFLICT';
                }

                /** @return array<string, string> */
                public function details(): array
                {
                    return $this->command === null
                        ? ['errorCode' => $this->errorCode()]
                        : ['errorCode' => $this->errorCode(), 'command' => $this->command];
                }
            }
            PHP);
    }

    /** @return list<string> the body of `Shared\SubjectNotPristine` */
    public static function subjectNotPristine(): array
    {
        return explode("\n", <<<'PHP'
            /** A create named a subject that already has events: final, never retried. */
            final class SubjectNotPristine extends DomainViolation
            {
                public function __construct(public readonly string $subject, ?\Throwable $previous = null)
                {
                    parent::__construct(sprintf('Subject %s already has events', $subject), 0, $previous);
                }

                public function errorCode(): string
                {
                    return 'SUBJECT_NOT_PRISTINE';
                }
            }
            PHP);
    }
}
