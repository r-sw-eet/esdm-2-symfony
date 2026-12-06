<?php

declare(strict_types=1);

namespace App\Shared\Subscription;

/**
 * What caused a command a policy or process manager sends: the reactor, the event it reacted to and
 * the command's index. Written with the command's events, it makes a reaction handed in again a no-op.
 */
final class Causation
{
    /** The request attribute an emitted command carries its causation in; a client cannot set it. */
    public const ATTRIBUTE = '_causation';

    /** The UUID namespace of ids minted from a causation: the URL namespace, as in every generator (1001 M9). */
    private const NAMESPACE = '6ba7b811-9dad-11d1-80b4-00c04fd430c8';

    /** `<reactor>:<trigger>:<index>`, the reactor being the subscription id (1001 M9). */
    public static function causationId(string $reactor, string $sourceEventId, int $index = 0): string
    {
        return $reactor . ':' . $sourceEventId . ':' . $index;
    }

    /** The id a create mints for this causation: a UUIDv5, the same on every replay. */
    public static function mintedId(string $causation): string
    {
        $hash = sha1((string) hex2bin(str_replace('-', '', self::NAMESPACE)) . $causation);

        return sprintf(
            '%s-%s-5%s-%x%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            (hexdec($hash[16]) & 0x3) | 0x8,
            substr($hash, 17, 3),
            substr($hash, 20, 12),
        );
    }
}
