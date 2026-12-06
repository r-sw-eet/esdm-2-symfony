<?php

declare(strict_types=1);

namespace App\Shared\Process;

/** Sends an emitted command through the same path as a command from outside (0006 §6). */
interface CommandBus
{
    /**
     * @param array<string, mixed> $payload
     * @throws CommandRejected when validation, the lifecycle or a guard refuses it (final)
     */
    public function dispatch(string $command, array $payload, string $commandId): void;
}
