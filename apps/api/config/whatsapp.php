<?php

declare(strict_types=1);

use Modules\WhatsApp\Infrastructure\Onboarding\Dialog360Onboarding;
use Modules\WhatsApp\Infrastructure\Onboarding\FakeOnboarding;
use Modules\WhatsApp\Infrastructure\Onboarding\MetaEmbeddedSignup;
use Modules\WhatsApp\Infrastructure\Providers\Dialog360Provider;
use Modules\WhatsApp\Infrastructure\Providers\FakeProvider;
use Modules\WhatsApp\Infrastructure\Providers\LabProvider;
use Modules\WhatsApp\Infrastructure\Providers\MetaCloudProvider;
use Modules\WhatsApp\Infrastructure\Webhooks\Dialog360Webhook;
use Modules\WhatsApp\Infrastructure\Webhooks\FakeWebhook;
use Modules\WhatsApp\Infrastructure\Webhooks\LabWebhook;
use Modules\WhatsApp\Infrastructure\Webhooks\MetaCloudWebhook;

return [
    // Country code used for local numbers that start with 0 (Egypt).
    'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '20'),

    // Public base URL that providers call back (defaults to APP_URL). Use a tunnel URL locally.
    'webhook_base_url' => env('WHATSAPP_WEBHOOK_BASE_URL'),

    'queue' => env('WHATSAPP_QUEUE', 'default'),

    // What Meta sends to Trik's own address is stored without going through the whole framework (MetaIntake). `false`: every delivery
    // goes the usual way, which does the same.
    'short_intake' => (bool) env('WHATSAPP_SHORT_INTAKE', true),

    // Meta's default per-number throughput is 80 messages/s (up to 1,000 after an upgrade).
    'default_messages_per_second' => (int) env('WHATSAPP_DEFAULT_MPS', 80),

    // Drain jobs sending one broadcast at once (they share the number's rate; a send takes ~100-200 ms at the provider).
    'broadcast_drains' => (int) env('WHATSAPP_BROADCAST_DRAINS', 8),
    // Overrides of Meta's messaging tier per number (number id => messages a day). The tier itself is stored by the number
    // health check (#54); the daily broadcast limit is the lower of the account's (plan, override) and the tier
    // (DailyBroadcastLimit::tierLimit). Empty by default.
    'tier_limits' => [],

    // The most numbers one workspace may connect, whatever its plan (#267; the plan's `numbers` applies first where
    // billing is on). Test and System Lab numbers don't count.
    'max_numbers' => (int) env('WHATSAPP_MAX_NUMBERS', 20),

    // In-app onboarding (#48, #330): the provider a seller's "Connect WhatsApp" uses unless the request names one, and how
    // long a started signup can be completed. Production: 360dialog (ADR 0009) once D360_PARTNER_* are set.
    'onboarding' => [
        'provider' => env('WHATSAPP_ONBOARDING_PROVIDER', env('APP_ENV', 'production') === 'production' ? '360dialog' : 'fake'),
        'expires_minutes' => (int) env('WHATSAPP_ONBOARDING_EXPIRES_MINUTES', 60),
    ],

    // A drain run takes no new send after this many seconds, then queues a fresh run: it must end well inside the queue
    // worker's --timeout (60 s by default) so a worker never kills a run while a message is at the provider.
    'broadcast_run_seconds' => (int) env('WHATSAPP_BROADCAST_RUN_SECONDS', 30),

    // How many seconds of a campaign's sends the Go dispatcher holds at a time (ADR 0017); 1 to 120, far inside their lease.
    'dispatch_window_seconds' => (int) env('WHATSAPP_DISPATCH_WINDOW_SECONDS', 20),

    'retention' => [
        'webhook_events_months' => (int) env('WHATSAPP_WEBHOOK_RETENTION_MONTHS', 2),
        'inbound_keys_days' => (int) env('WHATSAPP_INBOUND_KEYS_DAYS', 30),
    ],

    // One adapter per provider. The fake one is refused in production.
    'adapters' => [
        '360dialog' => ['provider' => Dialog360Provider::class, 'webhook' => Dialog360Webhook::class, 'onboarding' => Dialog360Onboarding::class],
        'meta_cloud' => ['provider' => MetaCloudProvider::class, 'webhook' => MetaCloudWebhook::class, 'onboarding' => MetaEmbeddedSignup::class],
        'fake' => ['provider' => FakeProvider::class, 'webhook' => FakeWebhook::class, 'onboarding' => FakeOnboarding::class],
        // System Lab (ADR 0014): numbers of sandbox workspaces only; never offered when connecting a number
        'lab' => ['provider' => LabProvider::class, 'webhook' => LabWebhook::class],
    ],

    'providers' => [
        '360dialog' => [
            'base_url' => env('D360_BASE_URL', 'https://waba-v2.360dialog.io'),
            // Integrated Onboarding (#330): Trik's partner id and Partner API key (owner step: the partner agreement, #328)
            'partner_id' => env('D360_PARTNER_ID'),
            'partner_api_key' => env('D360_PARTNER_API_KEY'),
            'partner_api_url' => env('D360_PARTNER_API_URL', 'https://hub.360dialog.io/api/v2'),
            'hub_url' => env('D360_HUB_URL', 'https://hub.360dialog.com'),
        ],
        'meta_cloud' => [
            'graph_url' => env('META_GRAPH_URL', 'https://graph.facebook.com'),
            'graph_version' => env('META_GRAPH_VERSION', 'v24.0'),
            'app_secret' => env('META_APP_SECRET'),
            'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
            // Embedded Signup (#48, Tech Provider path #336): the Meta app id and its Embedded Signup configuration id
            'app_id' => env('META_APP_ID'),
            'embedded_signup_config_id' => env('META_ES_CONFIG_ID'),
        ],
    ],
];
