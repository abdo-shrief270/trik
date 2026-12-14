<?php

declare(strict_types=1);

/*
 * Billing (#147–#153, #292, #371). Money is in integer piastres (1 EGP = 100), never floats.
 *
 * EVERY PRICE, BUNDLE AND POLICY BELOW IS A PLACEHOLDER: Abdo sets prices. The bundles (300 / 1,500 / 5,000 orders)
 * and team sizes (1 / 5 / 50 people) come from the landing pricing page (apps/landing/app/utils/plans.ts and
 * pricing.plans in its locales); the landing page shows no prices yet ("Ask on WhatsApp").
 * A processed order is an order that enters Trik (ADR 0007), counted once by its id.
 */
return [
    'currency' => 'EGP',

    // Abdo sets prices: monthly price, orders included each month, price of each order past the bundle, people, numbers.
    'plans' => [
        'starter' => [
            'name' => 'Starter',
            'monthly_price' => (int) env('BILLING_STARTER_PRICE', 49_900),
            'included_orders' => 300,
            'overage_price' => 150,
            'seats' => 1,
            'numbers' => 1,
        ],
        'growth' => [
            'name' => 'Growth',
            'monthly_price' => (int) env('BILLING_GROWTH_PRICE', 149_900),
            'included_orders' => 1_500,
            'overage_price' => 100,
            'seats' => 5,
            'numbers' => 2,
        ],
        'pro' => [
            'name' => 'Pro',
            'monthly_price' => (int) env('BILLING_PRO_PRICE', 399_900),
            'included_orders' => 5_000,
            'overage_price' => 75,
            'seats' => 50,
            'numbers' => 5,
        ],
    ],

    // Paying a year up front: this percent off twelve monthly prices (#292). Abdo decides.
    'annual_discount_percent' => 15,

    // On sign-up (#150): every workspace starts a full trial of this plan. Abdo decides the length and the bundle.
    'trial' => [
        'days' => 14,
        'plan' => 'growth',
        'included_orders' => 100,
        // owners are emailed this many days before the trial ends
        'reminder_days' => [3, 1],
    ],

    // After a failed charge (#149): past_due, retried after these days (counted from the first failure), then after
    // `grace_days` the workspace is limited (a banner, no new campaigns; orders keep being confirmed).
    'dunning' => [
        'retry_days' => [1, 3, 5],
        'grace_days' => 7,
        // still unpaid this many days after the first failure: the subscription is cancelled (open invoices stay open)
        'cancel_after_days' => 30,
    ],

    // Egyptian VAT is 14%; off until Abdo registers Trik for VAT. The rate is in basis points (1400 = 14%).
    'vat' => [
        'enabled' => (bool) env('BILLING_VAT_ENABLED', false),
        'rate_basis_points' => 1_400,
    ],

    // Invoice numbers: TRK-2026-000001 (one sequence on the catalog, unique across shards; gaps are possible).
    'invoice_prefix' => 'TRK',
    'invoice_due_days' => 7,
    // the seller of record printed on invoices (Abdo fills it in once the company is registered)
    'issuer' => [
        'name' => env('BILLING_ISSUER_NAME', 'Trik'),
        'address' => env('BILLING_ISSUER_ADDRESS', ''),
        'tax_id' => env('BILLING_ISSUER_TAX_ID', ''),
    ],

    // The payment gateway (#149). `fake` works everywhere but production (it is refused there); paymob, fawry and
    // instapay are stubs until Trik has merchant accounts (see modules/Billing/README.md).
    'gateway' => env('BILLING_GATEWAY', 'fake'),
    'gateways' => [
        'fake' => [
            // signs the fake gateway's webhooks; defaults to a key derived from APP_KEY
            'secret' => env('BILLING_FAKE_SECRET'),
        ],
    ],

    'meter' => [
        // An order placed more than this many days before it entered Trik is a store's history (the backfill), not a
        // processed order: not counted. Abdo decides.
        'history_days' => 7,
    ],

    // Data export on exit (#153): a zip of CSVs, kept this long, at most `per_day` a day per workspace.
    'exports' => [
        'disk' => env('BILLING_EXPORT_DISK', 'local'),
        'ttl_hours' => 72,
        'per_day' => 3,
    ],
];
