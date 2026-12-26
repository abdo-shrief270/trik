<?php

declare(strict_types=1);

return [

    // Queue for store webhooks, refreshes and backfills.
    'queue' => env('COMMERCE_QUEUE', 'default'),

    // Base URL Shopify calls (OAuth callback, app URL, webhooks). Defaults to APP_URL.
    'public_url' => env('COMMERCE_PUBLIC_URL'),

    // Small pictures of products (#112): fetched once from where the store keeps them, kept as a thumbnail.
    'pictures' => [
        'max_bytes' => 10 * 1024 * 1024,
        'timeout' => 8, // for each of the address and its two redirects
        // new pictures a workspace may have fetched in a minute; the rest wait for the next time they are looked at
        'per_minute' => (int) env('COMMERCE_PICTURES_PER_MINUTE', 120),
        // a picture that couldn't be read isn't asked for again before this (an hour when the site didn't answer)
        'retry_hours' => 6,
        // the same address may show another picture one day
        'refresh_days' => 30,
    ],

    // Processed webhook deliveries are kept this long (debugging, support), then deleted.
    'webhook_retention_days' => (int) env('COMMERCE_WEBHOOK_RETENTION_DAYS', 30),

    'shopify' => [
        // From the app in the Shopify Dev Dashboard (Settings → Client credentials).
        'client_id' => env('SHOPIFY_CLIENT_ID', ''),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET', ''),
        // While rotating the secret, the old one still verifies webhooks and OAuth redirects.
        'previous_client_secret' => env('SHOPIFY_PREVIOUS_CLIENT_SECRET', ''),
        // The embedded apps (pages inside the Shopify admin): "client_id:secret[:previous_secret]", comma separated. One per
        // pilot shop (a custom-distribution app installs on one shop), and later the App Store's.
        'embedded_apps' => env('SHOPIFY_EMBEDDED_APPS', ''),
        // Where Shopify opens those pages (the app URL of shopify.app.embedded.toml): a host of its own, never the API's or
        // the web app's. Shopify refuses a domain with its own name in it.
        'embedded_url' => env('SHOPIFY_EMBEDDED_URL', 'https://embed.trik.chat'),
        // Ask Shopify for offline tokens that expire (an hour, with a refresh token), as it requires of every app created
        // since December 2026. Off only for an older app that must keep tokens without an expiry.
        'expiring_tokens' => (bool) env('SHOPIFY_EXPIRING_TOKENS', true),
        // Linking a shop from inside Shopify to a Trik workspace: how long the request waits.
        'link_ttl_seconds' => 1800,
        // System Lab (ADR 0014): signs synthetic webhooks for lab shops only; derived from APP_KEY when empty.
        'lab_secret' => env('SHOPIFY_LAB_SECRET', ''),

        // Least privilege for what Trik does: read orders and their fulfillments and customers;
        // write_orders is for the status / address write-back that comes next (asking for it now saves
        // every seller a second approval screen). read_all_orders (needs Shopify's approval) lets the
        // backfill reach 90 days; without it Shopify only serves the last 60.
        // #116 adds products, and the fulfilment orders Trik fulfils when an order ships in Trik (write_fulfillment).
        // write_order_edits: items changed with the customer (write_items). A store that approved Trik before it connects again.
        'scopes' => env('SHOPIFY_SCOPES', 'read_orders,write_orders,write_order_edits,read_fulfillments,read_customers,read_products,read_merchant_managed_fulfillment_orders,write_merchant_managed_fulfillment_orders'),

        // Quarterly Admin API version; supported for 12 months after release.
        'api_version' => env('SHOPIFY_API_VERSION', '2026-10'),

        'backfill_days' => (int) env('SHOPIFY_BACKFILL_DAYS', 90),

        // Install links and OAuth callbacks older than this are refused (replay).
        'oauth_max_age_seconds' => 600,
        // An install started in Shopify (App Store, install link) waits this long, in the browser that did it, for a
        // signed-in member to claim it into a workspace (POST /v1/commerce/shopify/claim).
        'claim_ttl_seconds' => 1800,

        // HTTP timeouts for Shopify calls, in seconds.
        'timeout' => (int) env('SHOPIFY_TIMEOUT', 15),
    ],

    // How long a store's stock number speaks for an order that isn't the store's own (one an agent made, #199); an older one
    // is not used. A store's own order goes by whether the number is from after it was placed.
    'stock_fresh_hours' => (int) env('COMMERCE_STOCK_FRESH_HOURS', 24),

    'easyorders' => [
        'base_url' => env('EASYORDERS_BASE_URL', 'https://api.easy-orders.net/api/v1/external-apps'),
        'install_url' => env('EASYORDERS_INSTALL_URL', 'https://app.easy-orders.net/#/install-app'),
        // Shown on EasyOrders' install screen.
        'app_name' => env('EASYORDERS_APP_NAME', 'Trik'),
        'app_description' => env('EASYORDERS_APP_DESCRIPTION', 'Trik confirms your cash-on-delivery orders on WhatsApp. | تريك بيأكد طلبات الدفع عند الاستلام على WhatsApp.'),
        'app_icon' => env('EASYORDERS_APP_ICON'),
        // What Trik asks for: read orders, update their status and add notes.
        'permissions' => 'orders:read,orders:update',
        // EasyOrders allows 40 calls a minute per key; Trik keeps under it.
        'calls_per_minute' => (int) env('EASYORDERS_CALLS_PER_MINUTE', 35),
        // An install link works this long.
        'install_ttl_seconds' => 1800,
        'timeout' => (int) env('EASYORDERS_TIMEOUT', 15),
    ],

    'woocommerce' => [
        // WooCommerce REST API v3 under the store's address (https only, public addresses only: App\Support\Http\SafeUrl).
        'api_path' => '/wp-json/wc/v3',
        // Calls a minute per store: shared hosting is easy to overload, and some hosts rate-limit /wp-json.
        'calls_per_minute' => (int) env('WOOCOMMERCE_CALLS_PER_MINUTE', 60),
        'backfill_days' => (int) env('WOOCOMMERCE_BACKFILL_DAYS', 90),
        // Orders (and products) read per backfill page; one page per job run.
        'page_size' => 50,
        'timeout' => (int) env('WOOCOMMERCE_TIMEOUT', 20),
        // Largest answer read from a WooCommerce site (a page of 50 orders is a few hundred KB); more is refused.
        'max_response_bytes' => 5 * 1024 * 1024,
        // The "approve Trik in WooCommerce" link (/wc-auth/v1/authorize) works this long.
        'authorize_ttl_seconds' => 1800,
        // The WordPress plugin's one-time code (connect with one button), 10 minutes at most.
        'plugin_code_ttl_seconds' => 600,
        'app_name' => env('WOOCOMMERCE_APP_NAME', 'Trik'),
        // The status a confirmed order gets in WooCommerce (write_status).
        'confirmed_status' => env('WOOCOMMERCE_CONFIRMED_STATUS', 'processing'),
    ],

    'sheets' => [
        // `google` calls Google; `fake` keeps sheets in Trik's durable store (tests, local, the System Lab). Production
        // uses `google` once GOOGLE_SHEETS_CLIENT_ID / _SECRET are set; until then connecting answers 503.
        'driver' => env('GOOGLE_SHEETS_DRIVER', env('APP_ENV', 'production') === 'production' ? 'google' : 'fake'),
        'client_id' => env('GOOGLE_SHEETS_CLIENT_ID', ''),
        'client_secret' => env('GOOGLE_SHEETS_CLIENT_SECRET', ''),
        // Least privilege that still opens a sheet the seller already has (drive.file would need Google's Picker).
        // `openid email`: the approving Google account, shown on the store (#564 review); non-sensitive scopes.
        'scope' => 'openid email https://www.googleapis.com/auth/spreadsheets',
        'oauth_max_age_seconds' => 600,
        // Minutes between syncs (the scheduler runs every minute and picks the stores that are due).
        'sync_minutes' => (int) env('GOOGLE_SHEETS_SYNC_MINUTES', 5),
        // Orders appended per sync, oldest first.
        'rows_per_sync' => 200,
        'timeout' => (int) env('GOOGLE_SHEETS_TIMEOUT', 20),
        // Largest answer read from Google.
        'max_response_bytes' => 5 * 1024 * 1024,
    ],

    'store_api' => [
        'requests_per_minute' => (int) env('STORE_API_REQUESTS_PER_MINUTE', 300),
        'workspace_requests_per_minute' => (int) env('STORE_API_WORKSPACE_REQUESTS_PER_MINUTE', 600),
        // Failed key checks per minute from one address before it is refused (429).
        'failures_per_minute' => 30,
        // Keys a store can have. A key replaced by a rotation (working for its last 24 hours) doesn't count; keys and
        // replaced keys together are capped at twice this, so rotating can't pile up keys.
        'keys_per_store' => 10,
        'rotation_overlap_hours' => 24,
        'custom_stores_per_workspace' => 10,
    ],

    'outbound_webhooks' => [
        'endpoints_per_store' => 5,
        'timeout' => 10,
        // A receiver's answer is read up to this much (only the status and 300 characters are kept); a 2xx over it
        // still counts as delivered.
        'max_response_bytes' => 1024 * 1024,
        // Seconds before each retry; after the last one the delivery is failed (replay it from the log).
        'backoff' => [60, 300, 1800, 7200, 21600, 43200],
        'retention_days' => 30,
        // Deliveries sent per drain run before the job hands the worker back.
        'per_run' => 100,
    ],
];
