<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The plan catalogue moves from config (`billing.plans`) to the catalog, editable in Trik HQ (owner staff only,
 * `platform.plans.manage`). Every database gets the table and the same launch rows (like `addresses_districts`); only
 * the catalog's rows are read.
 *
 * - billing_plans: one row per plan. Money in piastres. `active = false` hides a plan from new subscribers (those on
 *   it keep it). `version` goes up with every change.
 * - billing_subscriptions.terms: the plan's terms as they were when the current term began (a copy, jsonb). Invoices,
 *   the bundle and the daily broadcast limit read this copy, so a price change never reaches a running term: it applies
 *   from the next renewal (or to new subscriptions). Rows that exist today get the launch terms.
 *
 * Launch prices (owner's decision, 2026-12-14): Starter 499 EGP / 300 orders / 1.50 per order over, Growth 1,499 /
 * 1,500 / 1.00, Pro 3,999 / 5,000 / 0.75; seats 1 / 5 / 50; numbers 1 / 2 / 5; daily broadcast limit 10,000 / 50,000 /
 * 250,000; 15% off paid yearly. Idempotent: an existing row is never overwritten (HQ's edits win).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists billing_plans (
                key varchar(32) primary key check (key ~ '^[a-z][a-z0-9_-]{1,31}$'),
                name_en varchar(60) not null,
                name_ar varchar(60) not null,
                monthly_price bigint not null check (monthly_price between 0 and 100000000),
                included_orders integer not null check (included_orders between 0 and 10000000),
                overage_price integer not null check (overage_price between 0 and 100000),
                seats integer not null check (seats between 1 and 10000),
                numbers integer not null check (numbers between 1 and 1000),
                daily_broadcast_limit integer not null check (daily_broadcast_limit between 0 and 1000000),
                annual_discount_percent smallint not null check (annual_discount_percent between 0 and 100),
                active boolean not null default true,
                sort_order integer not null default 0,
                version integer not null default 1,
                updated_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);

        DB::statement(<<<'SQL'
            insert into billing_plans (key, name_en, name_ar, monthly_price, included_orders, overage_price, seats, numbers,
                daily_broadcast_limit, annual_discount_percent, active, sort_order)
            values
                ('starter', 'Starter', 'البداية', 49900, 300, 150, 1, 1, 10000, 15, true, 10),
                ('growth', 'Growth', 'النمو', 149900, 1500, 100, 5, 2, 50000, 15, true, 20),
                ('pro', 'Pro', 'المحترفين', 399900, 5000, 75, 50, 5, 250000, 15, true, 30)
            on conflict (key) do nothing
            SQL);

        DB::statement('alter table billing_subscriptions add column if not exists terms jsonb');
        DB::statement(<<<'SQL'
            update billing_subscriptions s set terms = jsonb_build_object(
                'key', p.key, 'name_en', p.name_en, 'name_ar', p.name_ar, 'monthly_price', p.monthly_price,
                'included_orders', p.included_orders, 'overage_price', p.overage_price, 'seats', p.seats, 'numbers', p.numbers,
                'daily_broadcast_limit', p.daily_broadcast_limit, 'annual_discount_percent', p.annual_discount_percent,
                'version', p.version)
            from billing_plans p where p.key = s.plan and s.terms is null
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table billing_subscriptions drop column if exists terms');
        DB::statement('drop table if exists billing_plans');
    }
};
