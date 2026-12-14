<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/**
 * Text clean-up for Egyptian addresses (#109). Two forms:
 *  - display(): what people read: Western digits, no tatweel or diacritics, single spaces;
 *  - key(): what matching compares: also one alef, ي for ى, ه for ة, lower case, no leading "ال" / "el" / "al".
 */
final class ArabicText
{
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    private const LETTERS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي', 'ک' => 'ك', 'ی' => 'ي'];

    /** Western digits, no diacritics or tatweel, Arabic punctuation as Latin, single spaces. */
    public static function display(string $text): string
    {
        $s = strtr($text, self::DIGITS);
        $s = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s); // diacritics, superscript alef, tatweel
        $s = strtr($s, ['،' => ',', '؛' => ';', '؟' => '?', "\u{066B}" => '.', "\u{066C}" => ',']);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** One token's matching form: "الإسكندرية" → "اسكندريه", "El-Maadi" → "maadi". */
    public static function key(string $token): string
    {
        $s = strtr(mb_strtolower(self::display($token)), self::LETTERS);
        $s = (string) preg_replace('/^(ال(?=\p{L}{2})|el-|al-)/u', '', $s);

        return (string) preg_replace('/[^\p{L}\p{N}]/u', '', $s);
    }

    /** The matching form of a phrase: each word's key, joined with no spaces ("el sheikh zayed" → "sheikhzayed"). */
    public static function phraseKey(string $phrase): string
    {
        $words = preg_split('/[\s\-_.,،\/]+/u', self::display($phrase)) ?: [];
        $keys = [];
        foreach ($words as $w) {
            $k = self::key($w);
            if ($k !== '' && ! in_array($k, ['el', 'al', 'ال'], true)) {
                $keys[] = $k;
            }
        }

        return implode('', $keys);
    }

    /** A key with one byte per letter (Arabic letters as distinct ASCII symbols), so levenshtein() counts letters. */
    public static function ascii(string $key): string
    {
        return strtr($key, [
            'ا' => 'A', 'ب' => 'B', 'ت' => 'T', 'ث' => 'V', 'ج' => 'J', 'ح' => 'H', 'خ' => 'X', 'د' => 'D', 'ذ' => 'Z',
            'ر' => 'R', 'ز' => 'Y', 'س' => 'S', 'ش' => 'C', 'ص' => 'P', 'ض' => 'Q', 'ط' => 'U', 'ظ' => 'W', 'ع' => 'E',
            'غ' => 'G', 'ف' => 'F', 'ق' => 'K', 'ك' => 'L', 'ل' => 'O', 'م' => 'M', 'ن' => 'N', 'ه' => 'I', 'و' => '+',
            'ي' => '-', 'ء' => '*', 'پ' => 'B', 'چ' => 'J', 'گ' => 'G', 'ڤ' => 'F',
        ]);
    }

    /**
     * Splits an address into tokens: words, numbers and the separators that end a part (",", ";", newline, "-" between
     * spaces). Arabic letters stuck to digits are split ("ش9" → "ش", "9"); Franco words keep their digits ("share3").
     *
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $s = self::display(str_replace(["\r\n", "\r", "\n"], ' , ', $text));
        $s = (string) preg_replace('/(\p{Arabic})(\d)/u', '$1 $2', $s);
        $s = (string) preg_replace('/(\d)(\p{Arabic})/u', '$1 $2', $s);
        $s = (string) preg_replace('/([,;()\[\]|])/u', ' $1 ', $s);
        $s = (string) preg_replace('/\s[-–—]\s/u', ' , ', $s);
        // "ش." / "st." / "ع." abbreviations: drop the dot that is not a decimal point
        $s = (string) preg_replace('/(?<=\p{L})\.(?!\d)/u', ' ', $s);

        return array_values(array_filter(preg_split('/\s+/u', $s) ?: [], fn (string $t): bool => $t !== '' && $t !== '.' && $t !== '"' && $t !== "'"));
    }
}
