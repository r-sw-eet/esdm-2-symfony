<?php

declare(strict_types=1);

namespace App\Shared\External;

/** The inbound token check (0010 §3), done before anything else; a missing secret refuses all. */
final class Signature
{
    public static function signatureOk(string $kind, string $env, ?string $given, string $raw): bool
    {
        $secret = (string) getenv($env);
        if ($secret === '' || $given === null || $given === '') {
            return false;
        }
        if ($kind === 'bearer') {
            return str_starts_with($given, 'Bearer ') && hash_equals($secret, substr($given, 7));
        }
        $given = str_starts_with($given, 'sha256=') ? substr($given, 7) : $given;

        return hash_equals(hash_hmac('sha256', $raw, $secret), strtolower(trim($given)));
    }
}
