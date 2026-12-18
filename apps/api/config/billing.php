<?php

declare(strict_types=1);

/*
 * Billing (#147–#153, #292, #371). Money is in integer minor units of its currency (1 EGP = 100 piastres, 1 SAR = 100
 * halalas), never floats.
 *
 * Plan prices live in the database (`billing_plans`, and per currency `billing_plan_prices`: EGP, SAR, AED, USD; Trik
 * HQ → Plans). A workspace is billed in its workspace currency when plans can be priced in it, else in
 * `fallback_currency` (#147). The policies below are Abdo's decisions.
 * A processed order is an order that enters Trik (ADR 0007), counted once by its id.
 */
return [
    // the currency of the launch prices (the EGP row of every plan)
    'currency' => 'EGP',

    // workspaces whose currency plans can't be priced in (KWD, QAR, BHD, OMR, JOD, EUR) are billed in this one
    'fallback_currency' => env('BILLING_FALLBACK_CURRENCY', 'USD'),

    // The plans (prices, bundles, overage, seats, numbers, the daily broadcast limit, the annual discount) are in the
    // catalog table `billing_plans`, edited in Trik HQ by owner staff (Billing\Application\Plans, PlanEditor).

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
