<?php

declare(strict_types=1);

namespace App\Shared\Query;

/** Splits a raw query string by hand, because PHP's parser keeps only the last of repeated keys. */
final class QueryString
{
    /** @return array<string, list<string>> */
    public static function parse(string $raw): array
    {
        $out = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            $at = strpos($pair, '=');
            $key = self::text($at === false ? $pair : substr($pair, 0, $at));
            $out[$key][] = $at === false ? '' : self::text(substr($pair, $at + 1));
        }

        return $out;
    }

    /** Bytes that are no UTF-8 become a replacement character, since neither JSON nor the read store takes them. */
    private static function text(string $encoded): string
    {
        return mb_scrub(urldecode($encoded), 'UTF-8');
    }
}
