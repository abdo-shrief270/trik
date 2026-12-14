<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

use Normalizer;

/**
 * Messages that opt a customer out of marketing (#127): the whole message, once normalised, must be one of the stop
 * words; a stop word inside a longer sentence ("stop sending the wrong size") is not an opt-out.
 *
 * Normalising: Unicode NFKC (Arabic presentation forms become letters), invisible marks dropped, punctuation and spaces
 * trimmed from both ends, spaces collapsed, lower case; for Arabic, diacritics and tatweel removed, alef variants
 * (أ إ آ ٱ) to ا, taa marbuta ة to ه, alef maksura ى to ي.
 */
final class StopWords
{
    /** As people type them; compared after normalising both sides. */
    public const WORDS = ['stop', 'unsubscribe', 'إلغاء الاشتراك', 'الغاء الاشتراك', 'ايقاف', 'إيقاف', 'توقف'];

    /** Longer messages are never a stop word (and are not normalised). */
    private const MAX_LENGTH = 64;

    public static function matches(?string $text): bool
    {
        if ($text === null || $text === '' || strlen($text) > self::MAX_LENGTH * 4) {
            return false;
        }

        $normalised = self::normalise($text);

        foreach (self::WORDS as $word) {
            if ($normalised === self::normalise($word)) {
                return true;
            }
        }

        return false;
    }

    public static function normalise(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_KC);
        if (! is_string($text)) {
            return '';
        }

        $text = (string) preg_replace([
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{061C}\x{FEFF}]/u', // zero-width and direction marks
            '/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u',                  // diacritics, Quranic marks, tatweel
        ], '', $text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
        $text = (string) preg_replace('/^[\p{P}\p{Z}\s]+|[\p{P}\p{Z}\s]+$/u', '', $text);
        $text = (string) preg_replace('/[\p{Z}\s]+/u', ' ', $text);

        return mb_strtolower($text, 'UTF-8');
    }
}
