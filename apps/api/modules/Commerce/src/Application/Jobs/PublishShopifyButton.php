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
use Illuminate\Support\Facades\DB;
use Modules\Channels\Application\ShopChatAddress;
use Modules\Commerce\Application\Shopify\ShopifyApps;
use Modules\Commerce\Application\Shopify\ShopifyCallFailed;
use Modules\Commerce\Application\Shopify\ShopifyQueries;
use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Shopify\ShopifyAdminClient;

/**
 * Gives the shop's theme the address its "Ask us on WhatsApp" button opens (apps/shopify's theme extension): a metafield
 * that belongs to the app, which only the app can write and its theme block reads. No number to type in the theme editor,
 * and none on the page before Trik knows it. The page inside Shopify queues this when the address has changed.
 */
final class PublishShopifyButton implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 120;

    public function __construct(public readonly string $workspaceId, public readonly string $storeId)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    /** Only for a store of an embedded app (the others have no theme block), and only when there is something to change. */
    public static function dispatchIfChanged(Store $store): void
    {
        if (ShopifyApps::find($store->app_client_id)?->embedded === true && ($store->config['button_url'] ?? null) !== app(ShopChatAddress::class)->url()) {
            self::dispatch($store->workspace_id, $store->id);
        }
    }

    public function uniqueId(): string
    {
        return 'commerce-shopify-button:'.$this->storeId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, ShopifyAdminClient $client, ShopifyTokens $tokens, ShopChatAddress $address): void
    {
        $context->run($this->workspaceId, function () use ($client, $tokens, $address): void {
            $store = Store::query()->find($this->storeId);
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                return;
            }
            $url = $address->url();
            $shop = ShopDomain::fromShopify($store->shop_domain);

            try {
                $token = $tokens->for($store);
                $app = data_get($client->graphql($shop, $token, ShopifyQueries::APP_INSTALLATION, [], 2), 'currentAppInstallation.id');
                if (! is_string($app)) {
                    return;
                }
                $result = $url === null
                    ? $client->graphql($shop, $token, ShopifyQueries::METAFIELDS_DELETE, ['metafields' => [['ownerId' => $app, 'namespace' => 'trik', 'key' => 'chat_url']]], 10)
                    : $client->graphql($shop, $token, ShopifyQueries::METAFIELDS_SET, ['metafields' => [['ownerId' => $app, 'namespace' => 'trik', 'key' => 'chat_url', 'type' => 'url', 'value' => $url]]], 10);
            } catch (ShopifyCallFailed $e) {
                StoreHealth::afterFailure($store, $e, $this);

                return;
            }
            $errors = (array) data_get($result, ($url === null ? 'metafieldsDelete' : 'metafieldsSet').'.userErrors', []);
            if ($errors !== []) {
                report(new ShopifyCallFailed('Shopify refused the button\'s address: '.mb_substr((string) data_get($errors, '0.message', 'error'), 0, 200)));

                return;
            }
            DB::transaction(function () use ($url, $token): void {
                $store = Store::query()->lockForUpdate()->findOrFail($this->storeId);
                if ($store->access_token === $token) { // else another installation meanwhile: it gets the address of its own
                    $store->update(['config' => [...($store->config ?? []), 'button_url' => $url]]);
                }
            });
            StoreHealth::recovered($store);
        });
    }
}
