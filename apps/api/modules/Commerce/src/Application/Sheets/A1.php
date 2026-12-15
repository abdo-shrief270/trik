<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Sheets;

use InvalidArgumentException;

/** A1 notation: column letters, quoted tab names, ranges and cells. */
final class A1
{
    /** "A" → 0, "Z" → 25, "AA" → 26. */
    public static function index(string $column): int
    {
        if (preg_match('/^[A-Z]{1,2}$/', $column) !== 1) {
            throw new InvalidArgumentException("Not a column: {$column}");
        }
        $n = 0;
        foreach (str_split($column) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    public static function quote(string $sheet): string
    {
        return "'".str_replace("'", "''", $sheet)."'";
    }

    /** The whole column of a tab: 'Orders'!F:F. */
    public static function column(string $sheet, string $column): string
    {
        return self::quote($sheet)."!{$column}:{$column}";
    }

    public static function cell(string $sheet, string $column, int $row): string
    {
        return self::quote($sheet)."!{$column}{$row}";
    }

    /** @return array{0: string, 1: string} tab and column of 'Orders'!F:F */
    public static function parseColumnRange(string $range): array
    {
        if (preg_match("/^'((?:[^']|'')*)'!([A-Z]{1,2}):\\2$/", $range, $m) !== 1) {
            throw new InvalidArgumentException("Not a column range: {$range}");
        }

        return [str_replace("''", "'", $m[1]), $m[2]];
    }

    /** @return array{0: string, 1: string, 2: int} tab, column and row of 'Orders'!F12 */
    public static function parseCell(string $cell): array
    {
        if (preg_match("/^'((?:[^']|'')*)'!([A-Z]{1,2})(\\d+)$/", $cell, $m) !== 1) {
            throw new InvalidArgumentException("Not a cell: {$cell}");
        }

        return [str_replace("''", "'", $m[1]), $m[2], (int) $m[3]];
    }
}
