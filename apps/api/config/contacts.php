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

    // Dynamic segments (#75, #124): at most `max` per workspace; a count or a page of members runs under this statement
    // timeout (a heavier definition answers 503 segment-timeout); previews per person per minute.
    'segments' => [
        'max' => (int) env('CONTACTS_SEGMENTS_MAX', 100),
        'timeout_ms' => (int) env('CONTACTS_SEGMENTS_TIMEOUT_MS', 15_000),
        // work_mem (MB) for those statements: an order-history condition is a set of contact ids looked up by hash,
        // which Postgres only plans while the set fits in work_mem × hash_mem_multiplier; past that it scans the set
        // for every contact (minutes at 1M contacts with production's 16MB). 64MB keeps a set of ~2M ids hashed.
        'work_mem_mb' => (int) env('CONTACTS_SEGMENTS_WORK_MEM_MB', 64),
        'previews_per_minute' => 30,
    ],

    // The sales pipeline (#270): stages per workspace; deals per workspace.
    'pipeline' => [
        'max_stages' => 20,
        'max_lost_reasons' => 50,
    ],

    // "Do not message" tombstones of erased customers (OptOutTombstones, owner decision 2026-12-18): sealed with their
    // own secret, never APP_KEY, never stored or logged. `key`: TOMBSTONE_KEY, at least 32 bytes (raw, or `base64:…`);
    // production refuses to write a tombstone without it (an erasure then waits) and `platform:watch` alerts. Elsewhere
    // an empty key means one derived from APP_KEY. `previous_keys`: while rotating, comma-separated, newest first; a
    // tombstone sealed with one still matches and `trik:tombstones:rekey` moves them all to `key`. `legacy_app_key`:
    // tombstones written before the dedicated key (#588, an HMAC under a secret derived from APP_KEY and
    // APP_PREVIOUS_KEYS) still match; turn it off once `trik:tombstones:rekey --dry-run` counts no legacy row
    // (production alerts while it is on, and each legacy match is logged).
    'tombstones' => [
        'key' => (string) env('TOMBSTONE_KEY', ''),
        'previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('TOMBSTONE_PREVIOUS_KEYS', ''))))),
        // on by default outside production (builds of main wrote legacy rows there); production never had them
        'legacy_app_key' => (bool) env('TOMBSTONE_LEGACY_APP_KEY', env('APP_ENV') !== 'production'),
    ],

    // Duplicate merge (#273, #236): a merge can be undone for `undo_hours`; the scan keeps at most `max_pairs` open
    // suggestions and puts a name-only match in only when that name is shared by at most `name_group_max` contacts.
    'merge' => [
        'undo_hours' => (int) env('CONTACTS_MERGE_UNDO_HOURS', 24),
        'max_pairs' => 5_000,
        'name_group_max' => 5,
    ],
];
