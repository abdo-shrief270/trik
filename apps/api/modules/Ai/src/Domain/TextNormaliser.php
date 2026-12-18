<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/**
 * One form for Arabic and Latin text before matching or embedding (#257): no diacritics or tatweel, one alef, ya for
 * alef maqsura, ha for ta marbuta, hamza carriers folded, Arabic-Indic digits as Western digits, Latin lower case,
 * punctuation as spaces.
 */
final class TextNormaliser
{
    private const array MAP = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public static function normalise(string $text): string
    {
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
        $text = strtr($text, self::MAP);
        $text = mb_strtolower($text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        $n = self::normalise($text);

        return $n === '' ? [] : explode(' ', $n);
    }
}
