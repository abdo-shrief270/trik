<?php

declare(strict_types=1);

// Click-to-chat (#139, #128, #129, #243). Defaults Abdo may change; see modules/Channels/README.md.
return [
    // The base of public short links (`/c/{code}`, `/r/{code}`, `/w/{key}.js`): the API's own domain by default.
    'short_url' => rtrim((string) env('CHAT_LINKS_URL', env('APP_URL', 'http://localhost:8080')), '/'),

    // Orders are attributed to the newest touch (a message or click of a campaign, a chat link, an ad) at most this
    // many days before the order (last touch). The same setting as the campaign results report's window (#144).
    'attribution_days' => (int) env('ANALYTICS_ATTRIBUTION_DAYS', 7),

    // Public link requests per minute and IP (clicks, QR scans, the website button's script). High: the customers of a campaign share the
    // address of their mobile network. Codes that lead nowhere have a limit of their own, 60 (`customer-link` in Http/public.php).
    'public_per_minute' => (int) env('CHAT_LINKS_PER_MINUTE', 1200),

    // Chat links per workspace.
    'max_links' => (int) env('CHAT_LINKS_MAX', 500),

    // More channels (WP26). Instagram and Messenger go through Trik's own Meta app (Tech Provider): the same app as the
    // WhatsApp Cloud API (META_APP_ID, META_APP_SECRET). See modules/Channels/README.md.
    'meta' => [
        // `graph` talks to Meta; `fake` never leaves Trik (tests, local, the System Lab). Production refuses `fake`;
        // sandbox (lab) workspaces always use the fake client, whatever this says.
        'client' => env('META_MESSAGING_CLIENT', env('APP_ENV', 'production') === 'production' ? 'graph' : 'fake'),
        'graph_url' => rtrim((string) env('META_GRAPH_URL', 'https://graph.facebook.com'), '/'),
        'graph_version' => env('META_GRAPH_VERSION', 'v24.0'),
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        // the webhook handshake of /webhooks/meta/messaging (Messenger and Instagram), separate from WhatsApp's
        'webhook_verify_token' => env('META_MESSAGING_VERIFY_TOKEN'),
        // Facebook Login for Business configuration that asks for the Page and Instagram messaging permissions
        'login_config_id' => env('META_LOGIN_CONFIG_ID'),
        'redirect_uri' => env('META_LOGIN_REDIRECT_URI'),
        // Meta's human agent tag: a person may answer up to 7 days after the customer's last message (Messenger and
        // Instagram). Only once the app has the Human Agent permission approved.
        'human_agent' => (bool) env('META_HUMAN_AGENT_TAG', false),
        // private replies to comments (#254) and public replies, per account and hour. Conservative: Meta's own limits
        // are higher and change; a comment over the limit stays in the queue for a person.
        'private_replies_per_hour' => (int) env('CHANNELS_PRIVATE_REPLIES_PER_HOUR', 200),
        'public_replies_per_hour' => (int) env('CHANNELS_PUBLIC_REPLIES_PER_HOUR', 60),
        // one automatic private reply per commenter and post in this many hours (a person commenting ten times gets one)
        'auto_reply_author_hours' => (int) env('CHANNELS_AUTO_REPLY_AUTHOR_HOURS', 24),
        // a public reply's claim with no reply id is taken over after this many seconds (a worker died mid-call; at least 30)
        'public_reply_claim_seconds' => (int) env('CHANNELS_PUBLIC_REPLY_CLAIM_SECONDS', 120),
    ],

    // The website chat (#275).
    'webchat' => [
        // widgets per workspace
        'max_widgets' => (int) env('WEBCHAT_MAX_WIDGETS', 10),
        // a visitor's token lasts this many days (renewed each time the widget opens)
        'visitor_days' => (int) env('WEBCHAT_VISITOR_DAYS', 30),
        // messages a minute per visitor, and per IP (several visitors behind one IP)
        'messages_per_minute' => (int) env('WEBCHAT_MESSAGES_PER_MINUTE', 12),
        'ip_messages_per_minute' => (int) env('WEBCHAT_IP_MESSAGES_PER_MINUTE', 30),
        // new visitors an hour per IP (their first message creates them), and sessions a minute per IP
        'new_visitors_per_hour' => (int) env('WEBCHAT_NEW_VISITORS_PER_HOUR', 20),
        'sessions_per_minute' => (int) env('WEBCHAT_SESSIONS_PER_MINUTE', 300),
        // a widget's messages a minute, every visitor together (a flood from many IPs)
        'widget_messages_per_minute' => (int) env('WEBCHAT_WIDGET_MESSAGES_PER_MINUTE', 600),
        // a "continue on WhatsApp" code stays valid this many hours
        'handoff_hours' => (int) env('WEBCHAT_HANDOFF_HOURS', 72),
    ],
];
