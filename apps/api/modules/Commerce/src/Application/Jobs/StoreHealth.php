<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Commerce\Application\Shopify\ShopifyTokens;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * A store's health, shown in Settings › Stores: the last successful sync and the last error, as a stable code the
 * app explains in plain language (never a credential: details are cut and come from the store's answer). Codes:
 * credentials-rejected, store-unreachable, store-redirected, unsafe-url, permission-missing, rate-limited,
 * sheet-not-found, sheet-access-denied, sheet-columns-invalid, sheet-invalid-status, webhooks-not-registered,
 * store-error. Also what a store job does when a call fails (see StoreCallFailed).
 */
final class StoreHealth
{
    /** A successful call: at most one write a minute, and the error is cleared. */
    public static function ok(Store $store): void
    {
        if ($store->last_error === null && $store->last_sync_at !== null && $store->last_sync_at->gt(now()->subMinute())) {
            return;
        }
        $store->forceFill(['last_sync_at' => now(), 'last_error' => null, 'last_error_detail' => null, 'last_error_at' => null])->save();
    }

    public static function failed(Store $store, string $code, ?string $detail = null): void
    {
        $store->forceFill([
            'last_error' => mb_substr($code, 0, 64),
            'last_error_detail' => $detail === null ? null : mb_substr($detail, 0, 300),
            'last_error_at' => now(),
        ])->save();
    }

    /** @param ShouldQueue $job a queued job using InteractsWithQueue (it can release itself) */
    public static function afterFailure(Store $store, StoreCallFailed $e, ShouldQueue $job): void
    {
        if ($e->unauthorized) {
            // the seller removed the app (the app/uninstalled webhook may still be on its way)
            $store->update(['status' => StoreStatus::Uninstalled, ...ShopifyTokens::NONE, 'uninstalled_at' => now(),
                'last_error' => 'credentials-rejected', 'last_error_detail' => null, 'last_error_at' => now()]);

            return;
        }

        if ($e->retryAfter !== null && method_exists($job, 'release')) {
            $job->release($e->retryAfter);

            return;
        }

        throw $e; // permanent: reported and failed
    }
}
