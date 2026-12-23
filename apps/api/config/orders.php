<?php

declare(strict_types=1);

return [
    // CSV exports of the orders list and the confirmation board (W3, W5; the `order_exports` feature)
    'exports' => [
        'ttl_hours' => (int) env('ORDERS_EXPORTS_TTL_HOURS', 72),
        'per_day' => (int) env('ORDERS_EXPORTS_PER_DAY', 5),
        'max_rows' => (int) env('ORDERS_EXPORTS_MAX_ROWS', 200000),
        'disk' => env('ORDERS_EXPORTS_DISK', 'local'),
    ],
];
