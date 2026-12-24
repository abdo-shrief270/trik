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
use Modules\Commerce\Application\Shopify\ShopifyCallFailed;
use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * Keeps a quiet store connected. Shopify's refresh token ends after 90 days without use, and then only a person opening the
 * app could connect the store again; `commerce:sweep` queues this for a store nothing was sent to for a month.
 */
final class RenewShopifyToken implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Renewed when less than this is left: two months of tries before it would end. */
    public const int DAYS_LEFT = 60;

    public int $tries = 5;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $workspaceId, public readonly string $storeId)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'commerce-shopify-token:'.$this->storeId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, ShopifyTokens $tokens): void
    {
        $context->run($this->workspaceId, function () use ($tokens): void {
            $store = Store::query()->find($this->storeId);
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                return;
            }
            try {
                $tokens->for($store); // its hour is long over: this renews the pair
                StoreHealth::recovered($store);
            } catch (ShopifyCallFailed $e) {
                StoreHealth::afterFailure($store, $e, $this);
            }
        });
    }
}
