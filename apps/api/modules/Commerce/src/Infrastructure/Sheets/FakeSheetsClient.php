<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Sheets;

use App\Support\Cache\Durable;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Sheets\A1;
use Modules\Commerce\Application\Sheets\SheetsClient;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * Sheets kept in Trik's durable store, never Google (tests, local work, the System Lab). The OAuth step comes straight
 * back to Trik's callback with a fake code. A spreadsheet id `missing…` is not found and `denied…` is refused; any
 * other id is created on first use with one tab, "Orders".
 */
final class FakeSheetsClient implements SheetsClient
{
    public function configured(): bool
    {
        return true;
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return $redirectUri.'?'.http_build_query(['state' => $state, 'code' => 'fake-'.Str::random(16), 'scope' => (string) config('commerce.sheets.scope')]);
    }

    public function exchangeCode(string $code, string $redirectUri): array
    {
        if (! str_starts_with($code, 'fake-')) {
            throw new StoreCallFailed('Google refused the code.', null, false, 'credentials-rejected');
        }

        return ['refresh_token' => 'fake-refresh-'.Str::random(24), 'account' => 'sheets@example.com'];
    }

    public function spreadsheet(Store $store, string $spreadsheetId): array
    {
        $book = $this->book($spreadsheetId);

        return ['title' => $book['title'], 'sheets' => array_keys($book['sheets'])];
    }

    public function read(Store $store, string $spreadsheetId, array $ranges): array
    {
        $book = $this->book($spreadsheetId);
        $out = [];
        foreach ($ranges as $range) {
            [$sheet, $column] = A1::parseColumnRange($range);
            $rows = $book['sheets'][$sheet] ?? throw new StoreCallFailed("No tab {$sheet}.", null, false, 'sheet-not-found');
            $index = A1::index($column);
            $values = [];
            foreach ($rows as $row) {
                $values[] = isset($row[$index]) && $row[$index] !== '' ? [(string) $row[$index]] : [];
            }
            while ($values !== [] && end($values) === []) {
                array_pop($values);
            }
            $out[] = $values;
        }

        return $out;
    }

    public function append(Store $store, string $spreadsheetId, string $sheet, array $rows): void
    {
        $book = $this->book($spreadsheetId);
        if (! isset($book['sheets'][$sheet])) {
            throw new StoreCallFailed("No tab {$sheet}.", null, false, 'sheet-not-found');
        }
        foreach ($rows as $row) {
            $book['sheets'][$sheet][] = $row;
        }
        self::save($spreadsheetId, $book);
    }

    public function update(Store $store, string $spreadsheetId, array $cells): void
    {
        $book = $this->book($spreadsheetId);
        foreach ($cells as $a1 => $value) {
            [$sheet, $column, $row] = A1::parseCell($a1);
            if (! isset($book['sheets'][$sheet])) {
                throw new StoreCallFailed("No tab {$sheet}.", null, false, 'sheet-not-found');
            }
            for ($r = count($book['sheets'][$sheet]); $r < $row; $r++) {
                $book['sheets'][$sheet][] = [];
            }
            $cellsRow = $book['sheets'][$sheet][$row - 1];
            $index = A1::index($column);
            for ($c = count($cellsRow); $c < $index; $c++) {
                $cellsRow[] = '';
            }
            $cellsRow[$index] = $value;
            $book['sheets'][$sheet][$row - 1] = array_values($cellsRow);
        }
        self::save($spreadsheetId, $book);
    }

    /**
     * A spreadsheet for tests and the Lab: tabs => rows of cells.
     *
     * @param  array<string, list<list<string>>>  $sheets
     */
    public static function seed(string $spreadsheetId, string $title, array $sheets): void
    {
        self::save($spreadsheetId, ['title' => $title, 'sheets' => $sheets]);
    }

    /** @return array<string, list<list<string>>> */
    public static function sheets(string $spreadsheetId): array
    {
        return self::stored($spreadsheetId)['sheets'] ?? [];
    }

    /** @return array{title: string, sheets: array<string, list<list<string>>>} */
    private function book(string $spreadsheetId): array
    {
        if (str_starts_with($spreadsheetId, 'missing')) {
            throw new StoreCallFailed('Spreadsheet not found.', null, false, 'sheet-not-found');
        }
        if (str_starts_with($spreadsheetId, 'denied')) {
            throw new StoreCallFailed('No access to the spreadsheet.', null, false, 'sheet-access-denied');
        }
        $book = self::stored($spreadsheetId);
        if ($book === null) {
            $book = ['title' => 'Trik orders', 'sheets' => ['Orders' => []]];
            self::save($spreadsheetId, $book);
        }

        return $book;
    }

    /** @return array{title: string, sheets: array<string, list<list<string>>>}|null */
    private static function stored(string $spreadsheetId): ?array
    {
        $raw = Durable::store()->get(self::key($spreadsheetId));
        if (! is_array($raw) || ! is_array($raw['sheets'] ?? null)) {
            return null;
        }
        $sheets = [];
        foreach ($raw['sheets'] as $name => $rows) {
            $sheets[(string) $name] = array_values(array_map(
                fn (mixed $row): array => array_values(array_map(fn (mixed $c): string => is_scalar($c) ? (string) $c : '', is_array($row) ? $row : [])),
                is_array($rows) ? $rows : [],
            ));
        }

        return ['title' => is_string($raw['title'] ?? null) ? $raw['title'] : '', 'sheets' => $sheets];
    }

    /** @param array{title: string, sheets: array<string, list<list<string>>>} $book */
    private static function save(string $spreadsheetId, array $book): void
    {
        Durable::store()->put(self::key($spreadsheetId), $book, now()->addDays(30));
    }

    private static function key(string $spreadsheetId): string
    {
        return 'commerce:fake-sheets:'.$spreadsheetId;
    }
}
