<?php

declare(strict_types=1);

/*
 * Selling in chat (WP23). The feature flag is `trik.features.chat_commerce`.
 */
return [
    // Back-in-stock alerts (#199) sent per workspace per run (`selling:stock-alerts`, every five minutes). The rest wait
    // for the next run that queues the workspace (a product of it changed, or the next full sweep), oldest first.
    'stock_alerts_per_run' => (int) env('SELLING_STOCK_ALERTS_PER_RUN', 200),
    // Between full sweeps `selling:stock-alerts` asks only about the products changed since its last run; a full sweep (every
    // waiting product, a page at a time) runs this often, for alerts that had to wait (quiet hours, a closed window, the cap).
    'stock_alerts_full_sweep_minutes' => (int) env('SELLING_STOCK_ALERTS_FULL_SWEEP_MINUTES', 30),
];
