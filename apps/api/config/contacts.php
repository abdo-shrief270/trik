<?php

/*
 * Contacts core (#73–#79, #55, #78). Defaults chosen for the first pilots; Abdo may change them.
 */
return [
    // Customer value tiers (#74), from delivered orders: VIP at either threshold (value in piastres), regular from
    // `regular_orders` delivered orders, new below.
    'value' => [
        'regular_orders' => (int) env('CONTACTS_REGULAR_ORDERS', 2),
        'vip_orders' => (int) env('CONTACTS_VIP_ORDERS', 5),
        'vip_value' => (int) env('CONTACTS_VIP_VALUE', 500_000), // 5,000 EGP
    ],

    // The derived `refusals` risk flag (#79): refused at the door this many times, or this refusal rate over at least
    // `min_finished` orders that reached the door.
    'flags' => [
        'refusals' => (int) env('CONTACTS_FLAG_REFUSALS', 2),
        'refusal_rate' => (float) env('CONTACTS_FLAG_REFUSAL_RATE', 0.5),
        'min_finished' => (int) env('CONTACTS_FLAG_MIN_FINISHED', 2),
    ],

    // CSV import (#55): bigger files are queued; the file waits on this disk for the job, then is deleted.
    'imports' => [
        'max_kilobytes' => 5120,
        'max_rows' => 50_000,
        'sync_rows' => 2_000,
        'disk' => env('CONTACTS_IMPORTS_DISK', 'local'),
    ],

    // CSV export (#78): built in the queue, kept `ttl_hours`, at most `per_day` a day per workspace.
    'exports' => [
        'ttl_hours' => (int) env('CONTACTS_EXPORTS_TTL_HOURS', 72),
        'per_day' => (int) env('CONTACTS_EXPORTS_PER_DAY', 5),
        'disk' => env('CONTACTS_EXPORTS_DISK', 'local'),
    ],

    // Custom attributes per workspace (#73).
    'attributes' => [
        'max' => 50,
    ],
];
