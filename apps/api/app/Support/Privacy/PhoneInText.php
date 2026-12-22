<?php

declare(strict_types=1);

namespace App\Support\Privacy;

/**
 * Finds a customer's phone inside free text (a stored webhook payload, a delivery body) for a privacy erasure, the way a
 * store or a client wrote it: `+20 101 234 5678`, `0020-1012345678`, `010 1234 5678`, `(010) 1234-5678`…
 *
 * Follow-up 2026-12-22: stripping every non-digit and looking for the national digits anywhere matched run-together
 * digits (an order number, a timestamp, two fields side by side) and could erase unrelated rows; matching only the
 * unspaced number missed spaced ones. The pattern here matches the number on token boundaries (no digit right before or
 * after it), with up to two separators (space, tab, `.`, `-`, `/`, parentheses, a JSON-escaped tab) between any two digits, and these
 * prefixes before its last 9 digits: `+` or `00` and the whole head (the country code and what precedes the last 9),
 * or a trunk `0` and any ending of the head (`0` + `1` for Egypt's `010…`), or nothing.
 *
 * The same text works as a PostgreSQL regular expression (`payload::text ~ ?`) and, with delimiters, in PHP (matches()).
 */
final class PhoneInText
{
    /** Up to two separators: whitespace, `.`, `/`, `(`, `)`, `-`, or a JSON-escaped tab or line break (`\t`, `\n` in jsonb text). */
    private const string SEP = '(?:[[:space:]./()-]|\\\\[tn]){0,2}';

    /** The pattern for $phone (digits, wa_id format), or null when it has fewer than 9 digits (too short to look for). */
    public static function pattern(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 9) {
            return null;
        }
        $tail = substr($digits, -9);
        $head = substr($digits, 0, -9);

        $alternatives = [];
        if ($head !== '') {
            $alternatives[] = '(?:\+|00)?'.self::SEP.self::spaced($head);
            for ($i = 1; $i < strlen($head); $i++) {
                $alternatives[] = '0?'.self::SEP.self::spaced(substr($head, $i));
            }
        }
        $alternatives[] = '0?';
        $prefix = '(?:'.implode('|', array_map(fn (string $a): string => '(?:'.$a.')', $alternatives)).')';

        return '(?:^|[^0-9])'.$prefix.self::SEP.self::spaced($tail).'(?:$|[^0-9])';
    }

    /** Does $text hold $phone (pattern())? */
    public static function matches(string $text, string $phone): bool
    {
        $pattern = self::pattern($phone);

        return $pattern !== null && preg_match('~'.str_replace('~', '\~', $pattern).'~', $text) === 1;
    }

    private static function spaced(string $digits): string
    {
        return implode(self::SEP, str_split($digits));
    }
}
