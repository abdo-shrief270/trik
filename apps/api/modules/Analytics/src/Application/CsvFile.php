<?php

declare(strict_types=1);

namespace Modules\Analytics\Application;

use App\Support\Csv\CsvWriter;

/** A report as CSV for spreadsheets: UTF-8 with a BOM (Excel), through CsvWriter (numbers as they are, text that looks like a formula neutralised). */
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
        fwrite($out, CsvWriter::BOM);
        CsvWriter::row($out, $columns);
        foreach ($rows as $row) {
            CsvWriter::row($out, array_map(fn (string $c): int|float|string|bool|null => $row[$c] ?? null, $columns));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
