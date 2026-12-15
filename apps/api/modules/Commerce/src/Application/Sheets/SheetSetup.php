<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Sheets;

use App\Support\Http\Problem;
use Illuminate\Database\UniqueConstraintViolationException;
use Modules\Commerce\Application\Jobs\StoreHealth;
use Modules\Commerce\Application\Jobs\SyncGoogleSheet;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\StoreRouter;

/**
 * Choosing the spreadsheet, tab and columns of a Sheets store. Trik opens the spreadsheet once (the seller is waiting
 * for the answer), writes the column titles if the tab's first row is empty, and queues the first sync.
 * Must run inside the workspace.
 */
final class SheetSetup
{
    public function __construct(private readonly SheetsClient $client, private readonly StoreRouter $router) {}

    /** "https://docs.google.com/spreadsheets/d/<id>/edit#gid=0" or the id itself. */
    public static function spreadsheetId(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('#/spreadsheets/d/([A-Za-z0-9_-]{10,100})#', $input, $m) === 1) {
            return $m[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{10,100}$/', $input) === 1 ? $input : null;
    }

    /** @param array<string, string> $columns */
    public function apply(Store $store, string $spreadsheetId, string $sheet, array $columns, string $language): Store
    {
        $route = $this->router->byShop(Platform::Sheets, $spreadsheetId);
        if ($route !== null && $route['store_id'] !== $store->id) {
            throw Problem::conflict('store-connected-elsewhere', 'This spreadsheet is already synced with another Trik store.');
        }

        try {
            $book = $this->client->spreadsheet($store, $spreadsheetId);
            if (! in_array($sheet, $book['sheets'], true)) {
                throw Problem::unprocessable('sheet-not-found', 'The spreadsheet has no tab with that name.');
            }
            $first = $this->client->read($store, $spreadsheetId, array_values(array_map(fn (string $l): string => A1::column($sheet, $l), $columns)));
            $headerEmpty = array_reduce($first, fn (bool $empty, array $rows): bool => $empty && ($rows[0] ?? []) === [], true);
            if ($headerEmpty) {
                $cells = [];
                foreach ($columns as $field => $letter) {
                    $cells[A1::cell($sheet, $letter, 1)] = SheetColumns::TITLES[$field][$language];
                }
                $this->client->update($store, $spreadsheetId, $cells);
            }
        } catch (StoreCallFailed $e) {
            StoreHealth::failed($store, $e->reason ?? 'store-error', $e->getMessage());
            throw match ($e->reason) {
                'sheet-not-found' => Problem::unprocessable('sheet-not-found', 'Trik can\'t find that spreadsheet. Check the link.'),
                'sheet-access-denied' => Problem::unprocessable('sheet-access-denied', 'The Google account you connected can\'t open that spreadsheet.'),
                default => Problem::make(503, 'sheets-unavailable', 'Google didn\'t answer. Try again in a minute.'),
            };
        }

        try {
            $store->update([
                'shop_domain' => $spreadsheetId,
                'name' => mb_substr($book['title'] !== '' ? $book['title'] : 'Google Sheets', 0, 255),
                'config' => [...$store->config, 'spreadsheet_id' => $spreadsheetId, 'title' => $book['title'], 'sheet' => $sheet, 'columns' => $columns, 'language' => $language, 'cursor' => $store->config['cursor'] ?? ['created_at' => now()->format('Y-m-d H:i:s.uP'), 'id' => '00000000-0000-0000-0000-000000000000']],
                'backfill' => ['status' => 'queued'],
            ]);
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('store-connected-elsewhere', 'This spreadsheet is already synced with another Trik store.');
        }
        StoreHealth::ok($store);
        SyncGoogleSheet::dispatch($store->workspace_id, $store->id)->afterCommit();

        return $store;
    }
}
