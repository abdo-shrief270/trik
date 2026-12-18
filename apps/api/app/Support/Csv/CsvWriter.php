<?php

declare(strict_types=1);

namespace App\Support\Csv;

/**
 * The one way Trik writes a CSV row for a spreadsheet: every text cell (headers included, SKUs, names, workspace and
 * campaign names, custom field keys) goes through SpreadsheetCell, so a value starting with = + - @, a tab or a carriage
 * return opens as text, never as a formula (CSV injection). Numbers stay numbers, null is empty, booleans are
 * true/false. Rows use RFC 4180 quoting only (no backslash escape).
 */
final class CsvWriter
{
    public const string BOM = "\xEF\xBB\xBF";

    /**
     * @param  resource  $handle
     * @param  array<int|string, int|float|string|bool|null>  $cells
     */
    public static function row($handle, array $cells): void
    {
        fputcsv($handle, array_map(self::cell(...), array_values($cells)), escape: '');
    }

    public static function cell(int|float|string|bool|null $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            default => SpreadsheetCell::safe($value),
        };
    }
}
