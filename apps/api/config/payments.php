<?php

declare(strict_types=1);

return [
    // Deposits for risky COD orders (#191): the gateway payment links go through. Only `fake` exists today (refused in
    // production); Paymob or Fawry, on the seller's own account, come later (modules/Payments/README.md).
    'deposit_gateway' => env('PAYMENTS_DEPOSIT_GATEWAY', 'fake'),
    // The fake gateway's webhook secret (X-Fake-Signature); empty = derived from APP_KEY. Never used in production.
    'fake_secret' => env('PAYMENTS_FAKE_SECRET', ''),
    // Where deposit proofs are stored (#192): the private local disk, like data exports, until media storage (#94).
    'proof_disk' => env('PAYMENTS_PROOF_DISK', 'local'),
    'proof_max_kb' => (int) env('PAYMENTS_PROOF_MAX_KB', 5120),
    // Paymob on the seller's own account (#205): UNTESTED AGAINST THE LIVE API, off until checked with a test account
    'paymob' => [
        'enabled' => (bool) env('PAYMENTS_PAYMOB_ENABLED', false),
        'base_url' => env('PAYMENTS_PAYMOB_BASE_URL', 'https://accept.paymob.com'),
    ],
];
