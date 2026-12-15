<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use App\Support\Csv\SpreadsheetCell;

/** A report as CSV for spreadsheets: UTF-8 with a BOM (Excel), numbers as they are, text that looks like a formula neutralised. */
final class CsvFile
{
    /**
     * @param  list<string>  $columns
     * @param  list<array<string, int|float|string|bool|null>>  $rows
     */
    public static function render(array $columns, array $rows): string
    {
        $out = fopen('php://temp', 'w+');
        if ($out === false) {
            return '';
        }
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map(SpreadsheetCell::safe(...), $columns), escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(fn (string $c): string => self::cell($row[$c] ?? null), $columns), escape: '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private static function cell(int|float|string|bool|null $v): string
    {
        return match (true) {
            $v === null => '',
            is_bool($v) => $v ? 'true' : 'false',
            is_int($v), is_float($v) => (string) $v,
            default => SpreadsheetCell::safe($v),
        };
    }
}
