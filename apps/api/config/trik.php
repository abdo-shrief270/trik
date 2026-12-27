<?php

declare(strict_types=1);

return [
    // Idempotency-Key responses (App\Support\Http\Idempotency). Only 2xx responses are kept, for 24 h, on the durable
    // store (the never-evicting queue instance in production): keep entries small.
    'idempotency' => [
        // Cache store (null = `cache.durable`, else the default store).
        'store' => env('IDEMPOTENCY_STORE'),
        // A larger response body is not kept: a retry with the same key and body gets 409 `idempotency-replay-unavailable`
        // (the write never runs twice), a different body still gets 422 `idempotency-key-reused`.
        'max_body_bytes' => (int) env('IDEMPOTENCY_MAX_BODY_BYTES', 64 * 1024),
        // Budget for stored entries per account (#516), counted in bytes (body + 512 B overhead per entry) per fixed
        // window, per user and per workspace; 0 = no limit. Over budget a response is still returned but not stored
        // (`Idempotency-Stored: false`, one log line per scope and window): a retry runs again. On `idempotency:required`
        // routes (sends, orders) an exhausted budget is a 429 `idempotency-budget-exceeded` before the write runs instead.
        // The workspace counts only once its membership is verified. Defaults: ~4 MiB/h/user
        // is about 7,000 small entries an hour, 16 MiB/h/workspace.
        'budget' => [
            'window_seconds' => (int) env('IDEMPOTENCY_BUDGET_WINDOW', 3600),
            'user_bytes_per_window' => (int) env('IDEMPOTENCY_BUDGET_USER_BYTES', 4 * 1024 * 1024),
            'workspace_bytes_per_window' => (int) env('IDEMPOTENCY_BUDGET_WORKSPACE_BYTES', 16 * 1024 * 1024),
        ],
    ],

    // The general limit of the API (RateLimiter 'api'), per minute: per signed-in person, wherever they are, and per address
    // for requests nobody is signed in to. A screen asks for 10 to 30 things as it opens, and people keep several tabs.
    // The stricter named limits (sign-in, search, exports, public pages) come on top.
    'api' => [
        'rate_per_minute' => max(1, (int) env('API_RATE_PER_MINUTE', 600)),
        'guest_rate_per_minute' => 120,
        // The pages a shop's customers open (payment, tracking), per address instead of the guests' rate: phones of one mobile network share
        // one, and an open page reads four times a minute. Wrong links and one link's reads have limits of their own (`customer-link`).
        'customer_pages_per_minute' => 1200,
    ],

    // Largest accepted request body (also enforce at the edge).
    'max_body_bytes' => [
        'api' => (int) env('MAX_BODY_BYTES_API', 2 * 1024 * 1024),
        // POST /v1/media (#94): the largest file WhatsApp takes (a 100 MB document) plus the form around it. Caddy matches.
        'media_uploads' => (int) env('MAX_BODY_BYTES_MEDIA_UPLOADS', 101 * 1024 * 1024),
        'webhooks' => (int) env('MAX_BODY_BYTES_WEBHOOKS', 1024 * 1024),
        // WhatsApp (/webhooks/whatsapp*): Meta batches several changes in one delivery (up to ~3 MB seen); a refused
        // batch is retried and then dropped, so it gets more room than the other webhooks. Caddy matches it (5 MiB).
        'whatsapp_webhooks' => (int) env('MAX_BODY_BYTES_WHATSAPP_WEBHOOKS', 5 * 1024 * 1024),
    ],

    // Per-account limits (#424): `default` applies unless staff set an override in Trik HQ (platform_limit_overrides);
    // staff with platform.accounts.manage can set up to `ceiling`, only platform.limits.above_ceiling (the owner) more.
    // 0 turns the thing off. App\Support\Limits\Limit reads these; AccountLimits gives the effective value.
    'limits' => [
        // workspaces in one organization (stops abuse; raise per customer)
        'max_workspaces_per_organization' => [
            'default' => (int) env('MAX_WORKSPACES_PER_ORGANIZATION', 10),
            'ceiling' => (int) env('LIMIT_CEILING_WORKSPACES_PER_ORGANIZATION', 50),
        ],
        // open (pending, unexpired) team invitations in one workspace
        'max_open_invitations' => [
            'default' => (int) env('MAX_OPEN_INVITATIONS', 100),
            'ceiling' => (int) env('LIMIT_CEILING_OPEN_INVITATIONS', 500),
        ],
        // broadcast sends queued by one workspace per day (its time zone). The plan's daily broadcast limit applies where
        // billing is on (Starter 10,000 · Growth 50,000 · Pro 250,000, edited in HQ → Plans); this default where billing is
        // off or there is no plan. A campaign bigger than what is left today sends the rest the next day(s), in parts.
        'broadcast_daily_cap' => [
            'default' => (int) env('BROADCAST_DAILY_CAP', 50000),
            'ceiling' => (int) env('LIMIT_CEILING_BROADCAST_DAILY_CAP', 100000),
        ],
    ],

    // Features still being rolled out: 'all', 'none', or a comma-separated list of workspace ids
    // (pilot sellers first). Checked by the "feature:<name>" middleware.
    // Confirmation never starts for an order placed longer ago than this (store backfills, late imports).
    'confirmation' => [
        'max_order_age_hours' => (int) env('CONFIRMATION_MAX_ORDER_AGE_HOURS', 48),
        // "Confirm on WhatsApp" on a shop's thank-you page: how long its code is good for (at least 15).
        'shopper_code_minutes' => (int) env('CONFIRMATION_SHOPPER_CODE_MINUTES', 120),
    ],

    // Address confidence (#110): below this score an order's next action is fix_address, Risk counts the address as
    // incomplete, and a customer who taps Confirm is asked for the address in chat (#108).
    'addresses' => [
        'low_confidence' => (int) env('ADDRESS_LOW_CONFIDENCE', 60),
    ],

    // Couriers (#113, #114). The fake courier books shipments and takes signed tracking webhooks without calling anyone
    // (tests, local work, the System Lab): never on in production. Delivery updates and review requests skip orders
    // placed longer ago than max_order_age_days (a store backfill must not message old customers).
    'couriers' => [
        'fake' => [
            'enabled' => (bool) env('COURIERS_FAKE_ENABLED', env('APP_ENV', 'production') !== 'production'),
            'secret' => env('COURIERS_FAKE_SECRET'),
        ],
        'max_order_age_days' => (int) env('COURIERS_MAX_ORDER_AGE_DAYS', 30),
        // Bosta on the seller's own account (#202). UNTESTED AGAINST THE LIVE API: off until a pilot seller's sandbox check.
        'bosta' => [
            'enabled' => (bool) env('COURIERS_BOSTA_ENABLED', false),
            'base_url' => env('COURIERS_BOSTA_BASE_URL', 'https://app.bosta.co/api/v2'),
        ],
        // The polling fallback (#202): shipments on their way are read from the courier when no webhook came for this long.
        'poll_minutes' => (int) env('COURIERS_POLL_MINUTES', 120),
        'poll_limit' => (int) env('COURIERS_POLL_LIMIT', 2000),
        // Delivery rescue (#196): how long the customer has to answer after a failed attempt.
        'rescue_answer_hours' => (int) env('COURIERS_RESCUE_ANSWER_HOURS', 12),
        // Courier suggestion (#204): the shipments a courier needs in an area (then the governorate) before it is compared.
        'suggest_min_shipments' => (int) env('COURIERS_SUGGEST_MIN_SHIPMENTS', 20),
        'suggest_window_days' => (int) env('COURIERS_SUGGEST_WINDOW_DAYS', 180),
        // Return photos and Trik's own labels: the private local disk until media storage (#94).
        'disk' => env('COURIERS_DISK', 'local'),
        'return_photo_max_kb' => (int) env('COURIERS_RETURN_PHOTO_MAX_KB', 5120),
    ],

    // Template sends from people (the inbox, the messages API), per workspace per minute: the `template-sends` limiter.
    // Confirmations and campaigns don't count (they have their own pacing).
    'whatsapp' => [
        'template_sends_per_minute' => (int) env('TEMPLATE_SENDS_PER_MINUTE', 120),
    ],

    // Platform administration (ADR 0013). Cloudflare Access in front of the admin API: required in production
    // (missing team or AUD there means no admin access at all), optional elsewhere.
    'platform' => [
        'access' => [
            'required' => (bool) env('PLATFORM_ACCESS_REQUIRED', env('APP_ENV') === 'production'),
            'team_domain' => env('PLATFORM_ACCESS_TEAM_DOMAIN'), // e.g. trik.cloudflareaccess.com
            'aud' => env('PLATFORM_ACCESS_AUD'),                 // the Access application's AUD tag
        ],
        'session' => [
            'idle_minutes' => (int) env('PLATFORM_SESSION_IDLE_MINUTES', 30),
            'max_hours' => (int) env('PLATFORM_SESSION_MAX_HOURS', 8),
            'step_up_minutes' => (int) env('PLATFORM_STEP_UP_MINUTES', 10),
        ],
        'audit_retention_months' => 24,
        // HQ's failed-jobs list with a filter (?job=, ?queue=) searches the last 14 days in time slices, newest first
        // (#504): failed_jobs can hold millions of rows, and a filter that matches little reads them all. A page stops
        // after budget_ms (then `meta.partial`, and the cursor searches on); one slice may take at most slice_timeout_ms.
        'failed_jobs_search' => [
            'budget_ms' => (int) env('PLATFORM_FAILED_JOBS_SEARCH_BUDGET_MS', 2000),
            'slice_timeout_ms' => (int) env('PLATFORM_FAILED_JOBS_SLICE_TIMEOUT_MS', 1000),
            'slice_rows' => (int) env('PLATFORM_FAILED_JOBS_SLICE_ROWS', 10000),
        ],
    ],

    // System Lab (ADR 0014): where synthetic webhooks are sent. Empty = APP_URL (through Cloudflare and the edge, like a
    // provider); e.g. http://api:8080 to stay inside the server.
    // Trik HQ → Operations (#426): the release this container runs, and where backup.sh and deploy.sh write status
    'ops' => [
        'release' => env('APP_RELEASE'),
        'status_dir' => env('OPS_STATUS_DIR', '/var/trik/status'),
        // restore drills run monthly per repository (backup.sh drill N); one is due when the last is older than both
        'drill_every_days' => (int) env('OPS_DRILL_EVERY_DAYS', 30),
        'drill_grace_days' => (int) env('OPS_DRILL_GRACE_DAYS', 5),
    ],

    // Operational alerts (platform:watch, every minute, synchronously from the scheduler: never the queue).
    // PLATFORM_ALERT_URL is an external dead man's switch (a healthchecks.io check, period 1 min, grace 10 min): pinged
    // after each good run, `/fail` while an alert is open. Trik's owner staff are emailed too.
    'alerts' => [
        'webhook_url' => env('PLATFORM_ALERT_URL'),
        'failed_jobs' => [
            'rate_5m' => 25,            // failures in the last 5 minutes that open the alert (1 or more: warn)
            'recover_5m' => 10,         // an open alert stays open down to this many
            'total' => 100_000,         // failed_jobs rows kept (an estimate from pg_class)
            'total_recover' => 80_000,
            'reminder_minutes' => 60,   // also the hold: a notified alert (either one) stays open this long after its last notice
            'total_reminder_hours' => 24,
            'sample' => 1000,           // newest failures read for the top jobs
        ],
        // The other signals (OpsWatch, docs/runbooks/ops-alerts.md). Each alerts at its line and closes under its
        // recovery line, but not within `hold_minutes` of its last notice; `warn` (about half the line) shows in HQ only.
        'hold_minutes' => 60,
        'reminder_minutes' => 60,
        // queue.lag.<queue>: how long the oldest job waiting on each queue the workers serve has waited
        'queue_lag' => ['warn_seconds' => 150, 'alert_seconds' => 300, 'recover_seconds' => 120,
            'long' => ['warn_seconds' => 7200, 'alert_seconds' => 10_800, 'recover_seconds' => 7200]], // imports and exports (LongQueue): one may take an hour
        // webhooks.backlog: stored deliveries not processed yet (parked ones, which gave up, aside), every shard
        'webhooks' => [
            'warn_seconds' => 300, 'alert_seconds' => 600, 'recover_seconds' => 300,
            'warn_pending' => 2_500, 'alert_pending' => 5_000, 'recover_pending' => 2_500,
        ],
        // scheduler.overdue: one of these tasks is late (platform_schedule_runs.next_due_at). platform:watch itself is
        // never one: when the scheduler stops, the alert URL's silence says so. Matched on the command's name.
        'scheduler' => [
            'warn_seconds' => 150, 'alert_seconds' => 300,
            'critical_tasks' => ['whatsapp:sweep', 'queue:resume-stored', 'commerce:sweep', 'confirmation:tick', 'platform:run-deletions', 'whatsapp:maintain', 'platform:maintain', 'queue:prune-failed'],
        ],
        // backups.stale, from backups.json (`backup.sh check`, every 5 minutes; full backups on Sunday, differential
        // the other days): the check stopped, it found a problem (ok=false), no backup for a day and a half, or no full
        // backup for over a week
        'backups' => [
            'check_warn_minutes' => 15, 'check_alert_minutes' => 30,
            'backup_warn_hours' => 26, 'backup_alert_hours' => 36,
            'full_alert_hours' => 8 * 24,
            'reminder_hours' => 24,
        ],
        // redis.memory.<role>: used_memory / maxmemory (no maxmemory: unknown). The queue instance never evicts, so a
        // full one refuses writes; the cache instance evicts by design, so it only warns.
        'redis' => [
            'queue_warn' => 0.6, 'queue_alert' => 0.8, 'queue_recover' => 0.7,
            'cache_warn' => 0.95,
        ],
        // go.*: Redpanda and the Go services (ADR 0017, docs/runbooks/go-services.md), where they run. Read on the internal network.
        'go' => [
            'enabled' => (bool) env('GO_SERVICES', false),
            'metrics' => [
                'redpanda' => env('REDPANDA_METRICS_URL', 'http://redpanda:9644/public_metrics'),
                'webhook-intake' => env('GO_INTAKE_METRICS_URL', 'http://webhook-intake:9100/metrics'),
                'message-writer' => env('GO_WRITER_METRICS_URL', 'http://message-writer:9100/metrics'),
                'dispatcher' => env('GO_DISPATCHER_METRICS_URL', 'http://dispatcher:9100/metrics'),
            ],
            'down_alert_seconds' => 180,
            'behind_warn_seconds' => 150, 'behind_alert_seconds' => 300, // twice that for campaigns: a paused number keeps its batch
            'refused_alert' => 20,      // deliveries answered 503 in a minute
            // Redpanda's own line (storage_min_free_bytes, infra/production/compose.yml): it takes no more records under it
            'min_free_bytes' => (int) env('REDPANDA_MIN_FREE_BYTES', 21_474_836_480),
        ],
        // bounds every database read of the watch (a slow read is unknown, not a stuck scheduler)
        'statement_timeout_ms' => 5_000,
    ],

    'lab' => [
        'target' => env('LAB_TARGET'),
        'timeout' => (int) env('LAB_TIMEOUT', 10),
        // checks (#438): how long a journey step may wait for its effect, and a cap on a check's ticks (about 1/s)
        'step_timeout' => (int) env('LAB_STEP_TIMEOUT', 45),
        'check_max_ticks' => (int) env('LAB_CHECK_MAX_TICKS', 400),
        // Lab jobs run on their own queue in production (a dedicated lab worker), so they never take a worker from
        // real sellers or skew what a load run measures. "default" keeps them working where there is one worker.
        'queue' => env('LAB_QUEUE', 'default'),
        // load runs (#439): where they send (empty: the target above), and their guard rails
        'load' => [
            'target' => env('LAB_LOAD_TARGET'),
            'max_rate' => (int) env('LAB_LOAD_MAX_RATE', 500),
            'max_seconds' => (int) env('LAB_LOAD_MAX_SECONDS', 300),
            'concurrency' => (int) env('LAB_LOAD_CONCURRENCY', 64),
            'drain_seconds' => (int) env('LAB_LOAD_DRAIN_SECONDS', 300),
            'stop_error_rate' => (float) env('LAB_LOAD_STOP_ERROR_RATE', 0.01),
            'stop_real_backlog' => (int) env('LAB_LOAD_STOP_REAL_BACKLOG', 500),
            'tick_seconds' => 1.0, // one point per second (tests set 0)
        ],
    ],

    // Calls to addresses sellers give Trik (store sites, webhook endpoints): App\Support\Http\SafeUrl.
    'outbound' => [
        'ports' => [443],
    ],

    // The transactional outbox (#29, ADR 0006): contract events (packages/contracts/events) written in the change's
    // transaction for workspaces with the `outbox` feature, then published by `trik:outbox:relay` (every minute from the
    // scheduler). Transports: `log` (ids and schemas to the log, the default: Redpanda isn't deployed yet), `null`
    // (stamp as published, send nothing), `redpanda` (the Redpanda HTTP Proxy: REDPANDA_PROXY_URL). Delivery is at least
    // once: consumers deduplicate on `event_id` (ConsumedEvents).
    'outbox' => [
        'transport' => env('OUTBOX_TRANSPORT', 'log'),
        'batch' => (int) env('OUTBOX_BATCH', 500),
        'retention_days' => (int) env('OUTBOX_RETENTION_DAYS', 7),
        'redpanda' => [
            'proxy_url' => env('REDPANDA_PROXY_URL'),
            'topic_prefix' => env('REDPANDA_TOPIC_PREFIX', 'trik.'),
            'username' => env('REDPANDA_USERNAME'),
            'password' => env('REDPANDA_PASSWORD'),
            'timeout' => (int) env('REDPANDA_TIMEOUT', 5),
        ],
    ],

    // "New sign-in to your account" emails (E12), for every account: off in production until the owner turns them on. The
    // devices are remembered either way (Identity README).
    'sign_in_notices' => (bool) env('SIGN_IN_NOTICES', env('APP_ENV', 'production') !== 'production'),

    'features' => [
        'inbox' => env('FEATURE_INBOX', 'all'),
        'orders' => env('FEATURE_ORDERS', 'all'),
        // Store connectors (Shopify): pilot sellers first.
        'commerce' => env('FEATURE_COMMERCE', 'none'),
        // Store connectors beyond Shopify and EasyOrders (WP11: #118, #120, #121), each on top of `commerce`. On outside
        // production; off in production until each one is checked with a pilot seller.
        'commerce_woocommerce' => env('FEATURE_COMMERCE_WOOCOMMERCE', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'commerce_sheets' => env('FEATURE_COMMERCE_SHEETS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'commerce_custom' => env('FEATURE_COMMERCE_CUSTOM', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Refusal risk score (#115).
        'risk' => env('FEATURE_RISK', 'none'),
        // Campaigns v1: the consent ledger API (#76) and, next, campaigns (#123). Stop words revoke consent everywhere.
        'campaigns' => env('FEATURE_CAMPAIGNS', 'none'),
        // Billing (#147–#153): the seller's billing API, trial emails, the cycle and its limits. The usage meter always runs.
        'billing' => env('FEATURE_BILLING', 'none'),
        // Contacts core (#73–#79, #55, #78): profile, edits, block list, timeline, import and export. On everywhere: the
        // inbox customer panel reads it; set to none to hide the endpoints (the block list keeps working).
        'contacts' => env('FEATURE_CONTACTS', 'all'),
        // In-app WhatsApp onboarding (#48, #330): "Connect WhatsApp" through the provider's signup. On outside production
        // (the Fake provider); off in production until the BSP partner account is set up (D360_PARTNER_*).
        'whatsapp_onboarding' => env('FEATURE_WHATSAPP_ONBOARDING', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Message costs and reports (#133–#136, #140–#145, #226, #227): the meter, budgets, dashboard, funnel, agents,
        // campaign results, cost report, exports, digest and scheduled reports. The cost counters always run (data only).
        // Off in production until the screens ship; on elsewhere.
        'reports' => env('FEATURE_REPORTS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Confirmation power-ups (WP19). Each is off in production until Abdo turns it on for a pilot, on elsewhere.
        // The ladder's quiet hours and "a customer's text stops the reminders" (#194).
        'confirmation_ladder' => env('FEATURE_CONFIRMATION_LADDER', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // The agents' call queue (#193): every "needs a call" order becomes a call, claimed by one agent at a time.
        'call_queue' => env('FEATURE_CALL_QUEUE', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Risk actions (#190): deposit, call or hold at the seller's score thresholds (needs `risk` for the score).
        'risk_actions' => env('FEATURE_RISK_ACTIONS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Deposits (#191, #192): asked before a risky order is confirmed; manual proof for InstaPay and wallets.
        'deposits' => env('FEATURE_DEPOSITS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Deposit payment links. Only the FAKE gateway exists (refused in production whatever this says) until a real
        // gateway (Paymob, Fawry) is connected on the seller's own account.
        'deposit_links' => env('FEATURE_DEPOSIT_LINKS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Duplicate and fake order checks (#198): repeated phone or address, invalid numbers, numbers not on WhatsApp.
        'order_checks' => env('FEATURE_ORDER_CHECKS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Upsell at confirmation (#188): one add-on offered after the customer confirms on WhatsApp.
        'upsell' => env('FEATURE_UPSELL', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // The transactional outbox (#29): contract events of these workspaces go to events_outbox and the relay. Off
        // everywhere by default (System Lab workspaces have every feature, so the lab exercises it).
        'outbox' => env('FEATURE_OUTBOX', 'none'),
        // Campaigns sent by the Go dispatcher (#97, ADR 0017) instead of the PHP drains: only numbers on Meta or 360dialog,
        // and only with REDPANDA_PROXY_URL. Off everywhere by default. Safe to turn on or off in the middle of a campaign.
        'go_dispatcher' => env('FEATURE_GO_DISPATCHER', 'none'),
        // Automations (WP21: #245, #131, #130, #240): rules, flows, journeys, keyword answers and the recipe library. Off in
        // production until Abdo turns it on for a pilot; on elsewhere. Off: nothing new starts and the API answers 404;
        // runs already waiting stay where they are until it is on again.
        'automations' => env('FEATURE_AUTOMATIONS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Couriers (WP20: #202, #195, #196, #203, #204, #197): courier accounts, bulk handoff and labels, the polling
        // fallback, settlements, delivery rescue, scorecards, suggestions, returns and exchanges. Off in production until
        // a real courier is checked with a pilot seller; on elsewhere (the fake courier).
        'couriers' => env('FEATURE_COURIERS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // the seller's payment gateway accounts, payment links, the prepaid offer and refunds (WP20: #205, #215, #189)
        'payment_links' => env('FEATURE_PAYMENT_LINKS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // WP28 (#291, #293, #294, #296): branches and their routing, customers' direct data requests, retention
        // settings and the purge, Gulf countries (country, Hijri calendar) in the workspace settings. Off in production.
        'branches' => env('FEATURE_BRANCHES', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'data_requests' => env('FEATURE_DATA_REQUESTS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'retention' => env('FEATURE_RETENTION', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'gulf' => env('FEATURE_GULF', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Media (WP5: #94, #65): uploads, inbound media downloaded, scanned and stored, signed links, voice notes, and
        // deposit proofs on the media storage. Off in production until the storage (bucket or shared volume) and ClamAV
        // are set up; on elsewhere. Off: no downloads, the media endpoints answer 404, proofs keep the old path.
        'media' => env('FEATURE_MEDIA', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Interactive messages (WP5: #66): lists, link buttons and product cards from the inbox and the API (reply buttons
        // were already there). Off in production until the inbox screens ship; on elsewhere.
        'interactive_messages' => env('FEATURE_INTERACTIVE_MESSAGES', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Selling in chat (WP23: #119, #213, #214, #216, #217, #218, #219, #199, #122): the built-in catalogue, product lists
        // and collections, the in-chat cart and checkout, discounts, receipts, one-tap re-order, stock-aware replies,
        // back-in-stock alerts and the shipping calculator. Off in production until Abdo turns it on for a pilot; on
        // elsewhere. Off: the endpoints answer 404, customers' taps on old buttons are ignored and no alert is sent.
        'chat_commerce' => env('FEATURE_CHAT_COMMERCE', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // The developer platform (WP24: #286, #284, #285, #146, #287, #288, #208, #289): API keys, the public REST API under
        // /v1/public, webhooks, the messaging and one-time code APIs, Zapier/Make/n8n hooks and the order tracking page.
        // Off in production until Abdo turns it on for a pilot; on elsewhere. Off: keys answer 404 and nothing is sent.
        'developer_api' => env('FEATURE_DEVELOPER_API', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // True profit (WP25: #220, #221, #223): product costs, each order's profit and the profit reports. Off in
        // production until the screens ship and Abdo turns it on for a pilot; on elsewhere. Off: the endpoints answer 404
        // and no profit is computed.
        'profit' => env('FEATURE_PROFIT', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Ad spend (WP25: #222, #224): ad accounts, spend imports (API or CSV) and results per ad. Off in production; on
        // elsewhere. Off: the endpoints answer 404 and no account is synced.
        'ad_spend' => env('FEATURE_AD_SPEND', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // CRM depth (WP27: #75, #124, #270–#273, #236): dynamic segments (also as campaign audiences and an automation
        // condition), the sales pipeline and lost reasons, tasks and follow-ups, duplicate detection and merge. Off in
        // production until Abdo turns it on for a pilot; on elsewhere.
        'crm' => env('FEATURE_CRM', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Team supervision (WP27: #277–#280): the supervisor's live view, coaching notes, take-over, quality scorecards,
        // targets and the commission report, and the agents' activity (sign-in and active time). Off in production; on
        // elsewhere. Off: no activity is recorded.
        'supervision' => env('FEATURE_SUPERVISION', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // The AI assistant in the inbox (WP22: #233, #234, #232, #266): suggested replies, summaries, rewrites, spelling,
        // translation, voice note transcripts and the template category advisor. Off in production until a model is set
        // up (config/ai.php) and Abdo turns it on for a pilot; on elsewhere. Off: the endpoints answer 404.
        'ai_assist' => env('FEATURE_AI_ASSIST', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // The AI agent (WP22: #256–#265): knowledge, replies to customers, order actions, guardrails, hand-off, review and
        // results. Off in production; on elsewhere. Off: it never answers a customer and its endpoints answer 404.
        'ai_agent' => env('FEATURE_AI_AGENT', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // More channels (WP26): Instagram messages, story replies and mentions (#81) and Messenger (#82) in the inbox, with
        // their comments and private replies (#274, #254), through Trik's Meta app (Tech Provider); the website chat with
        // its WhatsApp hand-off (#275). Off in production until Abdo turns them on for a pilot (the Meta app needs
        // its messaging permissions approved first); on elsewhere, where only the fake Meta client runs.
        'instagram' => env('FEATURE_INSTAGRAM', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'messenger' => env('FEATURE_MESSENGER', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'webchat' => env('FEATURE_WEBCHAT', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // The UI refresh's seller APIs (API-SELLER.md): the notifications feed (W64) and the command bar (M5). Off in
        // production until the new screens ship; on elsewhere.
        'notifications' => env('FEATURE_NOTIFICATIONS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        'command_bar' => env('FEATURE_COMMAND_BAR', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // CSV exports of the orders list and the confirmation board (W3, W5). Off in production until the screens ship.
        'order_exports' => env('FEATURE_ORDER_EXPORTS', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Messages to customers carry Trik's own pages (/pay/<token>, /track/<token> on the web app) instead of the
        // gateway's or the courier's address. Off in production until the pages are live; off: the addresses of before.
        'customer_pages' => env('FEATURE_CUSTOMER_PAGES', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // Trik's pages inside the store itself (Shopify's admin, the WordPress plugin), the "Confirm on WhatsApp" of the
        // shop's thank-you page, and connecting WooCommerce with one button. Off in production until Abdo turns it on
        // for a pilot; on elsewhere. Off: /v1/store-pages answers 404, and stores connected today keep working as before.
        'store_pages' => env('FEATURE_STORE_PAGES', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
        // A number on the seller's own Meta app that also receives: its callback address, app secret and checks. Off in
        // production until Abdo turns it on; on elsewhere. Off: connecting by hand is as before (it only sends), and
        // numbers already set up this way keep sending and receiving.
        'own_meta_app' => env('FEATURE_OWN_META_APP', env('APP_ENV', 'production') === 'production' ? 'none' : 'all'),
    ],

    // The notifications feed (W64): how long notifications are kept
    'notifications' => [
        'keep_days' => (int) env('NOTIFICATIONS_KEEP_DAYS', 30),
        // "replied" and "needs a call" for the same customer within these minutes tell a person once (0: always both)
        'same_customer_minutes' => (int) env('NOTIFICATIONS_SAME_CUSTOMER_MINUTES', 5),
    ],

    // The command bar (M5): searches a person may run a minute in a workspace
    'search' => [
        'per_minute' => (int) env('SEARCH_PER_MINUTE', 90),
    ],
];
