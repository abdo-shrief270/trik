<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * Comment rules' keyword matching (#254): case, Arabic letter forms, diacritics, tatweel and Eastern digits folded (the
 * same folding as the inbox search), then a keyword matches as a whole word or phrase ("price" matches "Price?" and
 * "the price please", not "priceless"). A rule without keywords matches every comment.
 */
final class CommentText
{
    public static function fold(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
        $text = strtr($text, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    /** @param list<string> $keywords */
    public static function matches(array $keywords, string $text): bool
    {
        if ($keywords === []) {
            return true;
        }
        $folded = self::fold($text);
        foreach ($keywords as $keyword) {
            $k = self::fold($keyword);
            if ($k !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($k, '/').'(?![\p{L}\p{N}])/u', $folded) === 1) {
                return true;
            }
        }

        return false;
    }
}
