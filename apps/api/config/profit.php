<?php

return [
    // Where ad spend comes from (#222): `fake` (deterministic rows, never calls an ad platform) or `live` (each
    // account's platform API with its token) or `none` (accounts can't be connected; a CSV still can be imported): the
    // default in production, which refuses `fake`. Lab workspaces always use the fake one.
    'ad_spend_driver' => env('PROFIT_AD_SPEND_DRIVER') ?: (env('APP_ENV', 'production') === 'production' ? 'none' : 'fake'),
    // Days of spend each sync asks for (spend of the last days still moves while the platforms settle it).
    'sync_days' => (int) env('PROFIT_SYNC_DAYS', 3),
    // How far back a cost, rate or settings change recomputes orders (days).
    'recompute_days' => (int) env('PROFIT_RECOMPUTE_DAYS', 400),
    // Seconds a recompute waits, so a burst of changes to one day is computed once.
    'recompute_delay' => (int) env('PROFIT_RECOMPUTE_DELAY', 60),
    // Rows in one CSV import (product costs or ad spend), and its size in kilobytes.
    'csv_max_rows' => (int) env('PROFIT_CSV_MAX_ROWS', 20000),
    'csv_max_kb' => (int) env('PROFIT_CSV_MAX_KB', 4096),
    // The ad platforms' APIs (live driver only).
    'meta' => ['base_url' => env('PROFIT_META_GRAPH_URL', 'https://graph.facebook.com/v23.0')],
    'tiktok' => ['base_url' => env('PROFIT_TIKTOK_API_URL', 'https://business-api.tiktok.com/open_api/v1.3')],
    'google' => [
        'base_url' => env('PROFIT_GOOGLE_ADS_URL', 'https://googleads.googleapis.com/v21'),
        'developer_token' => env('PROFIT_GOOGLE_ADS_DEVELOPER_TOKEN'),
    ],
    'snapchat' => ['base_url' => env('PROFIT_SNAPCHAT_API_URL', 'https://adsapi.snapchat.com/v1')],
];
