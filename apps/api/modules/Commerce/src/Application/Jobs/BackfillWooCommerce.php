<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Modules\Commerce\Application\Catalog\Fields;
use Modules\Commerce\Application\Catalog\StoreCatalog;
use Modules\Commerce\Application\ImportStoreOrder;
use Modules\Commerce\Application\Shopify\UnmappableOrder;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Application\WooCommerce\WooCommerceMapper;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\WooCommerce\WooCommerceClient;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The WooCommerce import (#118), one page per run (the next page is a new job): first the orders modified in the last
 * 90 days, oldest first (imported like webhooks: versioned, so a newer webhook is never rolled back), then the
 * products. Progress is on the store's `backfill` (shown in Settings › Stores). Old orders never get a confirmation
 * message (the engine skips orders older than 48 hours).
 */
final class BackfillWooCommerce implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Pages at most per phase. */
    public const MAX_PAGES = 400;

    public int $tries = 10;

    public int $uniqueFor = 900;

    /** @param 'orders'|'products' $phase */
    public function __construct(public readonly string $workspaceId, public readonly string $storeId, public readonly string $phase, public readonly int $page)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return "commerce-woocommerce-backfill:{$this->storeId}:{$this->phase}:{$this->page}";
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, WooCommerceClient $client, WooCommerceMapper $mapper, ImportStoreOrder $import, StoreCatalog $catalog, WorkspaceLocale $locale): void
    {
        $context->run($this->workspaceId, function () use ($client, $mapper, $import, $catalog, $locale): void {
            $store = Store::query()->find($this->storeId);
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                return;
            }
            $size = (int) config('commerce.woocommerce.page_size', 50);
            $since = now()->subDays((int) config('commerce.woocommerce.backfill_days', 90))->startOfDay();
            $b = $store->backfill;
            if ($this->phase === 'orders' && $this->page === 1) {
                $b = ['status' => 'importing', 'since' => $since->toIso8601String(), 'started_at' => now()->toIso8601String(), 'count' => 0, 'skipped' => 0];
            }

            try {
                $result = $this->phase === 'orders'
                    ? $client->get($store, 'orders', ['per_page' => $size, 'page' => $this->page, 'modified_after' => $since->format('Y-m-d\TH:i:s'), 'dates_are_gmt' => 'true', 'orderby' => 'date', 'order' => 'asc'])
                    : $client->get($store, 'products', ['per_page' => $size, 'page' => $this->page, 'orderby' => 'id', 'order' => 'asc']);
            } catch (StoreCallFailed $e) {
                StoreHealth::failed($store, $e->reason ?? 'store-error', $e->getMessage());
                if ($e->retryAfter === null && ! $e->unauthorized) {
                    $store->update(['backfill' => [...$b, 'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300), 'finished_at' => now()->toIso8601String()]]);

                    return;
                }
                StoreHealth::afterFailure($store, $e, $this);

                return;
            }

            $rows = Fields::list($result['body']);
            if ($this->phase === 'orders') {
                foreach ($rows as $order) {
                    try {
                        $import->handle($store->id, $mapper->order($order, $store));
                        $b['count'] = (int) ($b['count'] ?? 0) + 1;
                    } catch (UnmappableOrder) {
                        $b['skipped'] = (int) ($b['skipped'] ?? 0) + 1;
                    }
                }
            } else {
                $currency = $locale->get($this->workspaceId)['currency'];
                $catalog->products($store, array_values(array_filter(array_map(fn (array $p) => $mapper->product($p, $currency), $rows))));
            }
            StoreHealth::ok($store);

            $more = count($rows) >= $size && $this->page < self::MAX_PAGES && ($result['total_pages'] === null || $this->page < $result['total_pages']);
            if ($more) {
                $store->update(['backfill' => $b]);
                self::dispatch($this->workspaceId, $this->storeId, $this->phase, $this->page + 1);
            } elseif ($this->phase === 'orders') {
                $store->update(['backfill' => [...$b, 'status' => 'done', 'finished_at' => now()->toIso8601String()]]);
                self::dispatch($this->workspaceId, $this->storeId, 'products', 1);
            }
        });
    }
}
