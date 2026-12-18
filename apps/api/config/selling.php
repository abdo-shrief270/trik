<?php

declare(strict_types=1);

/*
 * Selling in chat (WP23). The feature flag is `trik.features.chat_commerce`.
 */
return [
    // Back-in-stock alerts (#199) sent per workspace per run (`selling:stock-alerts`, every five minutes). The rest wait
    // for the next run, oldest first.
    'stock_alerts_per_run' => (int) env('SELLING_STOCK_ALERTS_PER_RUN', 200),
];
