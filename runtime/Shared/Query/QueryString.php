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
            $key = urldecode($at === false ? $pair : substr($pair, 0, $at));
            $out[$key][] = $at === false ? '' : urldecode(substr($pair, $at + 1));
        }

        return $out;
    }
}
