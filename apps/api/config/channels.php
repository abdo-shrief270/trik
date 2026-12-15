<?php

declare(strict_types=1);

// Click-to-chat (#139, #128, #129, #243). Defaults Abdo may change; see modules/Channels/README.md.
return [
    // The base of public short links (`/c/{code}`, `/r/{code}`, `/w/{key}.js`): the API's own domain by default.
    'short_url' => rtrim((string) env('CHAT_LINKS_URL', env('APP_URL', 'http://localhost:8080')), '/'),

    // Orders are attributed to the newest touch (a message or click of a campaign, a chat link, an ad) at most this
    // many days before the order (last touch). The same setting as the campaign results report's window (#144).
    'attribution_days' => (int) env('ANALYTICS_ATTRIBUTION_DAYS', 7),

    // Public link requests per minute and IP (clicks, QR scans, the website button's script).
    'public_per_minute' => (int) env('CHAT_LINKS_PER_MINUTE', 60),

    // Chat links per workspace.
    'max_links' => (int) env('CHAT_LINKS_MAX', 500),
];
