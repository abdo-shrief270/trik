<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

use Normalizer;

/**
 * Folds a customer's text for keyword matching (#131), so "السعر", "الْسِّعْر", "السعـــر" and "ألسعر" are one word, and
 * "٣" is "3": Unicode NFKC (Arabic presentation forms become letters), invisible and direction marks dropped, Arabic
 * diacritics, Quranic marks and tatweel removed, alef variants (أ إ آ ٱ) → ا, ة → ه, ى → ي, the Persian yeh and kaf
 * (ی ک, as a Persian or Urdu keyboard types them) → ي ك, Arabic-Indic (٠–٩) and
 * Persian (۰–۹) digits → 0–9, punctuation → space, spaces collapsed, lower case. The same rules as Contacts' stop words
 * and the inbox search (`trik_search_normalize`), plus the digits and the punctuation.
 */
final class TextNormalizer
{
    /** Longer texts are cut before folding: a keyword answer is for short questions. */
    public const int MAX_LENGTH = 1000;

    public static function fold(string $text): string
    {
        $text = mb_substr($text, 0, self::MAX_LENGTH, 'UTF-8');
        $normal = Normalizer::normalize($text, Normalizer::FORM_KC);
        $text = is_string($normal) ? $normal : $text;

        $text = (string) preg_replace([
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{061C}\x{FEFF}]/u',
            '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u',
        ], '', $text);
        $text = strtr($text, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي',
            // a Persian or Urdu keyboard types yeh and kaf as their own letters
            'ی' => 'ي', 'ک' => 'ك',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $text = (string) preg_replace('/[\p{P}\p{S}]+/u', ' ', $text);
        $text = trim((string) preg_replace('/[\p{Z}\s]+/u', ' ', $text));

        return mb_strtolower($text, 'UTF-8');
    }
}
