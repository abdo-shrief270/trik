<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Sheets;

use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * Google Sheets, behind an interface (#120): GoogleSheetsClient talks to Google (OAuth 2.0 with offline access, the
 * Sheets API v4); FakeSheetsClient keeps sheets in Trik's durable store for tests, local work and the System Lab.
 * `commerce.sheets.driver` chooses; sandbox workspaces always get the fake. Errors are StoreCallFailed with a
 * StoreHealth reason (sheet-not-found, sheet-access-denied, credentials-rejected, rate-limited, store-unreachable).
 */
interface SheetsClient
{
    public function configured(): bool;

    public function authorizeUrl(string $state, string $redirectUri): string;

    /**
     * @return array{refresh_token: string, account: string|null}
     *
     * @throws StoreCallFailed
     */
    public function exchangeCode(string $code, string $redirectUri): array;

    /**
     * @return array{title: string, sheets: list<string>}
     *
     * @throws StoreCallFailed
     */
    public function spreadsheet(Store $store, string $spreadsheetId): array;

    /**
     * Cell values of each A1 range ("'Orders'!A:A"), row by row (empty rows as []).
     *
     * @param  list<string>  $ranges
     * @return list<list<list<string>>>
     *
     * @throws StoreCallFailed
     */
    public function read(Store $store, string $spreadsheetId, array $ranges): array;

    /**
     * Adds rows after the sheet's last row (cells from column A).
     *
     * @param  list<list<string>>  $rows
     *
     * @throws StoreCallFailed
     */
    public function append(Store $store, string $spreadsheetId, string $sheet, array $rows): void;

    /**
     * Writes single cells ("'Orders'!F12" => "مؤكد").
     *
     * @param  array<string, string>  $cells
     *
     * @throws StoreCallFailed
     */
    public function update(Store $store, string $spreadsheetId, array $cells): void;
}
