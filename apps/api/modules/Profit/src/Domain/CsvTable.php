<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/**
 * A CSV file as rows of cells: UTF-8 (with or without BOM) or UTF-16; comma, semicolon or tab, from the first line.
 * Quoted cells may hold the delimiter and line breaks. Blank rows are dropped; line numbers are kept for errors.
 */
final class CsvTable
{
    /** @return list<array{line: int, cells: list<string>}> */
    public static function read(string $contents): array
    {
        if (str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF")) {
            $contents = (string) mb_convert_encoding(substr($contents, 2), 'UTF-8', str_starts_with($contents, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = (string) mb_convert_encoding($contents, 'UTF-8', 'Windows-1256');
        }
        $contents = (string) preg_replace("/\r\n?/", "\n", $contents);
        $first = preg_match('/^.*\S.*$/m', $contents, $m) === 1 ? $m[0] : '';
        $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($counts);
        $delimiter = (string) array_key_first($counts);

        $rows = [];
        $handle = fopen('php://memory', 'r+');
        if ($handle === false) {
            return [];
        }
        fwrite($handle, $contents);
        rewind($handle);
        $line = 0;
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $line++;
            $cells = array_map(fn (?string $c): string => trim((string) $c), $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[] = ['line' => $line, 'cells' => $cells];
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Maps a header row to field => column index with the patterns given (first match wins per field).
     *
     * @param  list<string>  $header
     * @param  array<string, string>  $patterns  field => regex on the lower-cased header cell
     * @return array<string, int>
     */
    public static function columns(array $header, array $patterns): array
    {
        $map = [];
        foreach ($patterns as $field => $regex) {
            foreach ($header as $i => $cell) {
                if (! in_array($i, $map, true) && preg_match($regex, mb_strtolower(trim($cell))) === 1) {
                    $map[$field] = $i;
                    break;
                }
            }
        }

        return $map;
    }

    /** A date cell (2026-12-01, 01/12/2026 day first, 2026/12/01) as Y-m-d, or null. */
    public static function date(string $cell): ?string
    {
        $c = strtr(trim($cell), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $c, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})/', $c, $m) === 1) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        if ($y < 2015 || $y > 2100 || ! checkdate($mo, $d, $y)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    /** A whole non-negative count ("1,234"), or null. */
    public static function count(string $cell): ?int
    {
        $c = str_replace([',', ' '], '', trim($cell));
        if ($c === '') {
            return 0;
        }

        return preg_match('/^\d{1,15}$/', $c) === 1 ? (int) $c : null;
    }
}
