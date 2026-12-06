<?php

declare(strict_types=1);

namespace App\Shared\Query;

/**
 * The text rules of proposals 0008 §4 and 0009 §2: the phone-book sort copy (DIN 5007 variant 2),
 * the words of a text with their second spellings, the light German stemmer and the optimal
 * string alignment distance. The app computes them itself so every store answers alike.
 */
final class Text
{
    private const FIRST = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'];
    private const SECOND = ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss'];
    private const SUFFIXES = ['ern', 'en', 'er', 'em', 'es', 'e', 's', 'n'];

    public static function nfc(string $text): string
    {
        $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);

        return $normalized === false ? $text : $normalized;
    }

    /**
     * Steps 1 to 4 of the sort copy: the words of a text, in order, repeats kept.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        return self::pieces(self::fold($text, self::FIRST));
    }

    /**
     * The words of a stored text, each with its second spelling (or null when it has none).
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public static function storedWords(string $text, bool $secondSpelling): array
    {
        $first = self::words($text);
        $second = $secondSpelling ? self::pieces(self::fold($text, self::SECOND)) : [];
        $out = [];
        foreach ($first as $i => $word) {
            // the replacements are letters, so both folds cut at the same places
            $alternative = $second[$i] ?? $word;
            $out[] = [$word, $alternative === $word ? null : $alternative];
        }

        return $out;
    }

    /** Sort copies kept between requests; the whole memo is cleared when full. */
    public const FOLDED_LIMIT = 50_000;

    /** @var array<string, string> */
    private static array $sortCopies = [];

    public static function sortCopy(string $text): string
    {
        // a worker answers many requests, and every list request sorts the same texts again
        if (isset(self::$sortCopies[$text])) {
            return self::$sortCopies[$text];
        }
        if (count(self::$sortCopies) >= self::FOLDED_LIMIT) {
            self::$sortCopies = [];
        }

        return self::$sortCopies[$text] = self::freshSortCopy($text);
    }

    private static function freshSortCopy(string $text): string
    {
        $words = [];
        foreach (self::words($text) as $word) {
            $words[] = (string) preg_replace_callback('/\d+/u', static function (array $m): string {
                $out = '';
                foreach (str_split($m[0], 99) as $run) {
                    $digits = ltrim($run, '0');
                    $digits = $digits === '' ? '0' : $digits;
                    $out .= sprintf('%02d', strlen($digits)) . $digits;
                }

                return $out;
            }, $word);
        }

        return implode(' ', $words);
    }

    /**
     * The light stemmer of 0009 §1: cuts the longest suffix that keeps ue, ae and oe whole, only when at
     * least 5 characters remain; a shorter suffix is never tried for length.
     */
    public static function stem(string $word): string
    {
        foreach (self::SUFFIXES as $suffix) {
            if (!str_ends_with($word, $suffix)) {
                continue;
            }
            $rest = substr($word, 0, -strlen($suffix));
            if ($suffix[0] === 'e' && preg_match('/[aou]$/', $rest) === 1) {
                continue;
            }

            return mb_strlen($rest) >= 5 ? $rest : $word;
        }

        return $word;
    }

    /** Insertions, deletions, replacements and swaps of neighbours, no part changed twice. */
    public static function osaDistance(string $a, string $b): int
    {
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $n = count($x);
        $m = count($y);
        $d = [];
        for ($i = 0; $i <= $n; $i++) {
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $m; $j++) {
            $d[0][$j] = $j;
        }
        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                $cost = $x[$i - 1] === $y[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $x[$i - 1] === $y[$j - 2] && $x[$i - 2] === $y[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $d[$n][$m];
    }

    /** Whether osaDistance($a, $b) <= $max; stops once a whole row exceeds $max, which no later row undercuts. */
    public static function within(string $a, string $b, int $max): bool
    {
        $ascii = preg_match('/[\x80-\xff]/', $a . $b) !== 1;
        if ($ascii) {
            // a swap costs two Levenshtein edits, so OSA <= Levenshtein <= 2 * OSA decides most pairs
            $plain = levenshtein($a, $b);
            if ($plain <= $max || $plain > 2 * $max) {
                return $plain <= $max;
            }
        }
        $x = $ascii ? str_split($a) : mb_str_split($a);
        $y = $ascii ? str_split($b) : mb_str_split($b);
        $n = $a === '' ? 0 : count($x);
        $m = $b === '' ? 0 : count($y);
        if (abs($n - $m) > $max) {
            return false;
        }
        $before = [];
        $previous = range(0, $m);
        for ($i = 1; $i <= $n; $i++) {
            $row = [$i];
            $least = $i;
            for ($j = 1; $j <= $m; $j++) {
                $cost = $x[$i - 1] === $y[$j - 1] ? 0 : 1;
                $d = min($previous[$j] + 1, $row[$j - 1] + 1, $previous[$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $x[$i - 1] === $y[$j - 2] && $x[$i - 2] === $y[$j - 1]) {
                    $d = min($d, $before[$j - 2] + 1);
                }
                $row[$j] = $d;
                $least = min($least, $d);
            }
            if ($least > $max) {
                return false;
            }
            $before = $previous;
            $previous = $row;
        }

        return $previous[$m] <= $max;
    }

    public static function length(string $word): int
    {
        return mb_strlen($word);
    }

    /** @param array<string, string> $umlauts */
    private static function fold(string $text, array $umlauts): string
    {
        $lower = mb_strtolower(self::nfc($text));
        $lower = strtr($lower, $umlauts);
        $decomposed = \Normalizer::normalize($lower, \Normalizer::FORM_D);

        return (string) preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $lower : $decomposed);
    }

    /** @return list<string> */
    private static function pieces(string $folded): array
    {
        $parts = preg_split('/[^\p{L}\p{Nd}]+/u', $folded, -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : array_values($parts);
    }
}
