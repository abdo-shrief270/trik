<?php

declare(strict_types=1);

return [
    // Trik's pages inside a store (StorePages module). Requests a minute: one store, and one address (a busy shop's admin
    // server answers for all its staff, and Shopify's pages call from the browser).
    'store_requests_per_minute' => (int) env('STORE_PAGES_STORE_PER_MINUTE', 240),
    'address_requests_per_minute' => (int) env('STORE_PAGES_ADDRESS_PER_MINUTE', 300),
    // Failed credentials a minute from one address before it is refused (429).
    'failures_per_minute' => 30,

    // Shoppers' confirm links a minute, per store and per address (the shop's own server asks for all of them): a flash sale's
    // checkouts, on their own counts so they never use up the page's.
    'shopper_links_per_minute' => (int) env('STORE_PAGES_SHOPPER_PER_MINUTE', 600),

    // Messages somebody inside the store can make Trik send.
    'send_again_per_order_hour' => 3,
    'send_again_per_store_hour' => (int) env('STORE_PAGES_SEND_AGAIN_PER_HOUR', 120),
    'test_messages_per_store_hour' => 5,

    // The day's numbers are kept this long, like the board's.
    'summary_cache_seconds' => 10,
];
