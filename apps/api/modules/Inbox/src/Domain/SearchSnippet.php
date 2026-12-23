<?php

declare(strict_types=1);

namespace Modules\Inbox\Domain;

use Normalizer;

/**
 * A short piece of a message around what the inbox search found in it (#548), as plain text in three parts (before,
 * the match, after: no HTML, no offsets to get wrong between PHP and JavaScript). Found the way the database's search
 * finds it (trik_search_normalize: NFKC, lower case, Arabic diacritics and tatweel dropped, alef, yeh and teh marbuta
 * forms and Arabic-Indic digits folded), mapped back to the original characters, so the match shows as written.
 */
final class SearchSnippet
{
    private const string FOLD_FROM = 'أإآٱىة٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹';

    private const string FOLD_TO = 'اااايه01234567890123456789';

    /**
     * @return array{before: string, text: string, after: string}|null null when the text doesn't contain the query
     */
    public static function around(string $text, string $query, int $before = 40, int $after = 80): ?array
    {
        $needle = self::fold($query);
        if ($needle === '') {
            return null;
        }
        $chars = mb_str_split(str_replace(["\r\n", "\r", "\n", "\t"], ' ', $text));
        $folded = '';
        $origin = []; // folded character index => original character index
        foreach ($chars as $i => $char) {
            foreach (mb_str_split(self::fold($char)) as $f) {
                $folded .= $f;
                $origin[] = $i;
            }
        }
        $at = mb_strpos($folded, $needle);
        if ($at === false) {
            return null;
        }
        $start = $origin[$at];
        $end = $origin[$at + mb_strlen($needle) - 1] + 1;
        $from = max(0, $start - $before);
        $to = min(count($chars), $end + $after);

        return [
            'before' => ($from > 0 ? '…' : '').ltrim(implode('', array_slice($chars, $from, $start - $from))),
            'text' => implode('', array_slice($chars, $start, $end - $start)),
            'after' => rtrim(implode('', array_slice($chars, $end, $to - $end))).($to < count($chars) ? '…' : ''),
        ];
    }

    /** trik_search_normalize() in PHP. */
    public static function fold(string $text): string
    {
        $text = mb_strtolower((string) (Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text));
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);

        return strtr($text, array_combine(mb_str_split(self::FOLD_FROM), mb_str_split(self::FOLD_TO)));
    }
}
