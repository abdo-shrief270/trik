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
use Modules\Commerce\Application\Shopify\ShopifyCallFailed;
use Modules\Commerce\Application\Shopify\ShopifyCatalogMapper;
use Modules\Commerce\Application\Shopify\ShopifyQueries;
use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The store's products (#116), 50 a page through GraphQL, one page per run (the next page is a new job, so a big
 * catalogue never holds a worker). After that, products/* webhooks keep them current.
 */
final class SyncShopifyProducts implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Pages at most (50 products each): 10,000 products. */
    public const MAX_PAGES = 200;

    public int $tries = 10;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $workspaceId, public readonly string $storeId, public readonly ?string $after = null, public readonly int $page = 1)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'commerce-shopify-products:'.$this->storeId.':'.$this->page;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, ShopifyAdminClient $client, ShopifyTokens $tokens, ShopifyCatalogMapper $mapper, StoreCatalog $catalog, WorkspaceLocale $locale): void
    {
        $context->run($this->workspaceId, function () use ($client, $tokens, $mapper, $catalog, $locale): void {
            $store = Store::query()->find($this->storeId);
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                return;
            }
            $shop = ShopDomain::fromShopify($store->shop_domain);
            if ($shop->isLab()) {
                return; // System Lab shops don't exist at Shopify
            }

            try {
                $data = $client->graphql($shop, $tokens->for($store), ShopifyQueries::PRODUCTS, ['after' => $this->after], 120);
            } catch (ShopifyCallFailed $e) {
                StoreHealth::afterFailure($store, $e, $this);

                return;
            }

            $currency = $locale->get($this->workspaceId)['currency'];
            $products = [];
            foreach (Fields::list(data_get($data, 'products.nodes')) as $node) {
                if (($p = $mapper->productNode($node, $currency)) !== null) {
                    $products[] = $p;
                }
            }
            $catalog->products($store, $products);
            StoreHealth::ok($store);

            $next = data_get($data, 'products.pageInfo.endCursor');
            if (data_get($data, 'products.pageInfo.hasNextPage') === true && is_string($next) && $this->page < self::MAX_PAGES) {
                self::dispatch($this->workspaceId, $this->storeId, $next, $this->page + 1);
            }
        });
    }
}
