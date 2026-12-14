<?php

declare(strict_types=1);

namespace App\Support\Csv;

/**
 * A CSV cell a spreadsheet opens as text, never as a formula (CSV injection): a value starting with = + - @, a tab or a
 * carriage return, also after leading spaces or other blanks (Excel and LibreOffice skip them), gets a leading quote.
 */
final class SpreadsheetCell
{
    public static function safe(string $text): string
    {
        return preg_match('/^[\s\x{00A0}\x{200B}-\x{200F}\x{FEFF}]*[=+\-@\t\r]/u', $text) === 1 ? "'".$text : $text;
    }
}
