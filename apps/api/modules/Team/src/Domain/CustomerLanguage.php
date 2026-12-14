<?php

declare(strict_types=1);

namespace Modules\Team\Domain;

/**
 * The language to answer a customer in (#132), from what they wrote: Arabic script → ar, Latin letters → en, otherwise
 * (a sticker, a photo, digits only) the fallback.
 */
final class CustomerLanguage
{
    public static function guess(?string $text, string $fallback = 'ar'): string
    {
        if ($text !== null && preg_match('/\p{Arabic}/u', $text) === 1) {
            return 'ar';
        }
        if ($text !== null && preg_match('/[A-Za-z]/', $text) === 1) {
            return 'en';
        }

        return $fallback;
    }

    /**
     * The text in that language, or in the other one when only one is set.
     *
     * @param  array<string, string|null>  $texts  {"ar": …, "en": …}
     */
    public static function pick(array $texts, string $language): ?string
    {
        foreach ([$language, $language === 'ar' ? 'en' : 'ar'] as $lang) {
            $text = $texts[$lang] ?? null;
            if (is_string($text) && trim($text) !== '') {
                return $text;
            }
        }

        return null;
    }
}
