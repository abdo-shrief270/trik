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
use Illuminate\Support\Str;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\WooCommerce\WooCommerceClient;

/**
 * After a WooCommerce store connects (#118): checks the keys, replaces Trik's webhooks in the store (orders, customers,
 * products) with new ones signed by a fresh secret and pointing at a fresh URL token (only its SHA-256 is kept), then
 * starts the import. Safe to run again (reconnecting does): the old "Trik: …" webhooks are removed first.
 */
final class SetUpWooCommerceStore implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const TOPICS = ['order.created', 'order.updated', 'customer.created', 'customer.updated', 'product.created', 'product.updated', 'product.deleted'];

    public int $tries = 6;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $workspaceId, public readonly string $storeId)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'commerce-woocommerce-setup:'.$this->storeId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, WooCommerceClient $client): void
    {
        $context->run($this->workspaceId, function () use ($client): void {
            $store = Store::query()->find($this->storeId);
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null) {
                return;
            }

            $hook = Str::random(48);
            $secret = Str::random(40);
            try {
                $client->get($store, 'orders', ['per_page' => 1]); // the keys work

                $page = 1;
                do {
                    $existing = $client->get($store, 'webhooks', ['per_page' => 100, 'page' => $page]);
                    foreach (is_array($existing['body']) ? $existing['body'] : [] as $webhook) {
                        if (is_array($webhook) && str_starts_with((string) ($webhook['name'] ?? ''), 'Trik: ') && isset($webhook['id'])) {
                            $client->delete($store, 'webhooks/'.(int) $webhook['id']);
                        }
                    }
                    $page++;
                } while ($page <= min(5, (int) ($existing['total_pages'] ?? 1)));

                // routable before WooCommerce pings the new webhooks
                $store->forceFill(['webhook_token_hash' => hash('sha256', $hook), 'webhook_secret' => $secret])->save();
                $url = ShopifyInstall::publicUrl().'/webhooks/woocommerce/'.$hook;
                foreach (self::TOPICS as $topic) {
                    $client->post($store, 'webhooks', ['name' => 'Trik: '.$topic, 'topic' => $topic, 'delivery_url' => $url, 'secret' => $secret, 'status' => 'active']);
                }
            } catch (StoreCallFailed $e) {
                StoreHealth::failed($store, $e->reason ?? 'webhooks-not-registered', $e->getMessage());
                if ($e->retryAfter !== null) {
                    $this->release($e->retryAfter);
                } elseif ($e->unauthorized) {
                    StoreHealth::afterFailure($store, $e, $this); // keys refused: the store is marked uninstalled
                } else {
                    $store->update(['backfill' => ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300), 'finished_at' => now()->toIso8601String()]]);
                }

                return;
            }

            StoreHealth::ok($store);
            BackfillWooCommerce::dispatch($this->workspaceId, $this->storeId, 'orders', 1);
        });
    }
}
