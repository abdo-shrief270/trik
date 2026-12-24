<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

use Modules\Commerce\Domain\Shopify\ShopifyApp;
use Modules\Commerce\Domain\Shopify\ShopifySignature;

/**
 * The Shopify apps this server knows, from the configuration only:
 *  - the primary one (`SHOPIFY_CLIENT_ID` / `_SECRET`): the app a seller connects from Trik (OAuth, not embedded);
 *  - the embedded ones (`SHOPIFY_EMBEDDED_APPS`, "client_id:secret[:previous_secret]", comma separated): the pages inside
 *    the Shopify admin. The primary app may be listed there too, once it is switched to embedded.
 * A store remembers which app its token came from (`commerce_stores.app_client_id`; null is the primary app).
 */
final class ShopifyApps
{
    public static function primary(): ?ShopifyApp
    {
        $id = (string) config('commerce.shopify.client_id');
        $secrets = self::secretsOf([config('commerce.shopify.client_secret'), config('commerce.shopify.previous_client_secret')]);
        if ($id === '' || $secrets === []) {
            return null;
        }

        return new ShopifyApp($id, $secrets, isset(self::embeddedById()[$id]));
    }

    /** @return list<ShopifyApp> */
    public static function embedded(): array
    {
        return array_values(self::embeddedById());
    }

    /** @return list<ShopifyApp> every app, each once */
    public static function all(): array
    {
        $apps = self::embeddedById();
        $primary = self::primary();
        if ($primary !== null && ! isset($apps[$primary->clientId])) {
            $apps = [$primary->clientId => $primary, ...$apps];
        }

        return array_values($apps);
    }

    /** The app a store's token came from (null: the primary one). Null when this server doesn't know it (any more). */
    public static function find(?string $clientId): ?ShopifyApp
    {
        if ($clientId === null) {
            return self::primary();
        }
        foreach (self::all() as $app) {
            if ($app->clientId === $clientId) {
                return $app;
            }
        }

        return null;
    }

    public static function findEmbedded(string $clientId): ?ShopifyApp
    {
        return self::embeddedById()[$clientId] ?? null;
    }

    /** The app whose secret signed this webhook, or null. */
    public static function signerOfWebhook(string $rawBody, string $header): ?ShopifyApp
    {
        foreach (self::all() as $app) {
            if (ShopifySignature::verifyWebhook($rawBody, $header, $app->secrets)) {
                return $app;
            }
        }

        return null;
    }

    /**
     * The embedded app whose secret signed this query (the page Shopify opens in its frame), or null.
     *
     * @param  array<string, mixed>  $query
     */
    public static function signerOfQuery(array $query): ?ShopifyApp
    {
        foreach (self::embedded() as $app) {
            if (ShopifySignature::verifyQuery($query, $app->secrets)) {
                return $app;
            }
        }

        return null;
    }

    /** Whether $clientId is the primary app's: what a store with no `app_client_id` uses. */
    public static function isPrimary(string $clientId): bool
    {
        return self::primary()?->clientId === $clientId;
    }

    /** @return array<string, ShopifyApp> by client id */
    private static function embeddedById(): array
    {
        $apps = [];
        foreach (explode(',', (string) config('commerce.shopify.embedded_apps')) as $entry) {
            $parts = array_map('trim', explode(':', $entry));
            $id = array_shift($parts);
            $secrets = self::secretsOf($parts);
            if ($id !== '' && $secrets !== []) {
                $apps[$id] = new ShopifyApp($id, $secrets, true);
            }
        }

        return $apps;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function secretsOf(array $values): array
    {
        return array_values(array_filter($values, fn (mixed $v): bool => is_string($v) && $v !== ''));
    }
}
