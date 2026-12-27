<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Bot protection on sign-up and password reset (#364): Cloudflare Turnstile. On only with both TURNSTILE_ENABLED and
    // the secret key (the site key is public: the edge's TURNSTILE_SITE_KEY, docs/runbooks/bot-check.md). Off by default.
    'turnstile' => [
        'enabled' => (bool) env('TURNSTILE_ENABLED', false),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    // Real-time push to web and mobile (#98). Empty url = disabled.
    'centrifugo' => [
        'url' => env('CENTRIFUGO_API_URL'),
        'api_key' => env('CENTRIFUGO_API_KEY'),
        // signs the connection tokens browsers connect with (the same secret as Centrifugo's); 32+ characters
        'token_secret' => env('CENTRIFUGO_TOKEN_HMAC_SECRET'),
    ],

];
