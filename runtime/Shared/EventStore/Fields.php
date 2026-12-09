<?php

declare(strict_types=1);

namespace App\Shared\EventStore;

/** An absent field is not stated; a present null is a value. */
final class Fields
{
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed> the field under its name, or nothing where it is absent
     */
    public static function stated(array $data, string $name, ?string $as = null): array
    {
        return array_key_exists($name, $data) ? [$as ?? $name => $data[$name]] : [];
    }

    /** @param array<string, mixed> $data */
    public static function value(array $data, string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $data) ? $data[$name] : $default;
    }
}
