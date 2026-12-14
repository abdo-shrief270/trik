<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/** The language Trik writes to a customer in: Arabic or English. */
final class ContactLanguage
{
    public const array CODES = ['ar', 'en'];

    /** A language as a seller types it in a spreadsheet (ar, Arabic, عربي, العربية, en, English, انجليزي…), or null. */
    public static function parse(string $value): ?string
    {
        $v = mb_strtolower(trim($value));

        return match (true) {
            in_array($v, ['ar', 'ara', 'arabic', 'عربي', 'عربى', 'العربية', 'العربيه', 'عربية'], true) => 'ar',
            in_array($v, ['en', 'eng', 'english', 'انجليزي', 'إنجليزي', 'انجليزى', 'الانجليزية', 'الإنجليزية', 'انكليزي'], true) => 'en',
            default => null,
        };
    }
}
