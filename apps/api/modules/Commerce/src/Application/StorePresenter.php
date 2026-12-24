<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Connectors\Connectors;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;

/** A store as the API shows it: never a token, key or secret, never the bulk operation id. */
final class StorePresenter
{
    public function __construct(private readonly Connectors $connectors) {}

    /**
     * Products, customers and open carts per store, three grouped queries for the whole list.
     *
     * @param  list<string>  $storeIds
     * @return array<string, array{products: int, customers: int, open_carts: int}>
     */
    public function counts(array $storeIds): array
    {
        if ($storeIds === []) {
            return [];
        }
        $count = fn (Builder $q): array => $q->whereIn('store_id', $storeIds)->groupBy('store_id')
            ->selectRaw('store_id, count(*) as n')->pluck('n', 'store_id')->map(fn (mixed $n): int => (int) $n)->all();
        $products = $count(DB::table('commerce_products')->where('status', 'active'));
        $customers = $count(DB::table('commerce_customers'));
        $carts = $count(DB::table('commerce_carts')->where('status', 'open'));

        $out = [];
        foreach ($storeIds as $id) {
            $out[$id] = ['products' => $products[$id] ?? 0, 'customers' => $customers[$id] ?? 0, 'open_carts' => $carts[$id] ?? 0];
        }

        return $out;
    }

    /**
     * @param  array{products: int, customers: int, open_carts: int}|null  $counts  computed for this store when null
     * @return array<string, mixed>
     */
    public function present(Store $store, ?array $counts = null): array
    {
        $b = $store->backfill;
        $c = $store->config ?? [];

        return [
            'id' => $store->id,
            'platform' => $store->platform->value,
            'shop_domain' => $store->shop_domain,
            'name' => $store->name,
            'url' => match ($store->platform) {
                Platform::WooCommerce => $c['url'] ?? null,
                Platform::Sheets => isset($c['spreadsheet_id']) ? 'https://docs.google.com/spreadsheets/d/'.$c['spreadsheet_id'] : null,
                default => null,
            },
            // Google Sheets: the Google account that approved, so the member sees whose spreadsheets they connected
            'account' => $store->platform === Platform::Sheets && is_string($c['account'] ?? null) ? $c['account'] : null,
            'status' => $store->status->value,
            'scopes' => $store->grantedScopes(),
            'capabilities' => $this->connectors->for($store->platform)->capabilities(),
            'installed_at' => $store->installed_at?->toIso8601String(),
            'uninstalled_at' => $store->uninstalled_at?->toIso8601String(),
            'last_webhook_at' => $store->last_webhook_at?->toIso8601String(),
            'settings' => (object) $store->effectiveSettings(), // {} for a platform without settings
            'health' => [
                'last_sync_at' => $store->last_sync_at?->toIso8601String(),
                'last_error' => $store->last_error,
                'last_error_detail' => $store->last_error_detail,
                'last_error_at' => $store->last_error_at?->toIso8601String(),
            ],
            'counts' => $counts ?? $this->counts([$store->id])[$store->id],
            'sheet' => $store->platform === Platform::Sheets && isset($c['spreadsheet_id']) ? [
                'spreadsheet_id' => $c['spreadsheet_id'], 'title' => $c['title'] ?? null, 'sheet' => $c['sheet'] ?? '',
                'columns' => (object) ($c['columns'] ?? []), 'language' => $c['language'] ?? 'ar',
            ] : null,
            'backfill' => [
                'status' => $b['status'] ?? 'none',
                'since' => $b['since'] ?? null,
                'imported' => (int) ($b['count'] ?? 0),
                'skipped' => (int) ($b['skipped'] ?? 0),
                'started_at' => $b['started_at'] ?? null,
                'finished_at' => $b['finished_at'] ?? null,
                'error' => $b['error'] ?? null,
            ],
        ];
    }
}
