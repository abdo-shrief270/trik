<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plan prices per currency and the overage setting (#147, owner decisions 2026-12-18). Additive only: the previous
 * release keeps reading `billing_plans.monthly_price` / `overage_price` (the EGP price, kept in step by PlanEditor) and
 * every new column has a default it can live with.
 *
 * - billing_plan_prices (every database, like billing_plans; only the catalog's rows are read): a plan's price in SAR,
 *   AED or USD, one row per plan and currency, integer minor units. The EGP price stays where it is
 *   (`billing_plans.monthly_price` / `overage_price`: one source, which the previous release edits too). A plan without a
 *   row in a currency is not offered to workspaces billed in it. No rows at first: Gulf and USD prices are set in HQ.
 * - billing_subscriptions.currency: the currency the subscription is billed in (its terms, invoices, credit, fixed
 *   codes); existing rows are EGP. `coupon_currency`: the currency of a fixed code's amount. `overage_mode` / `overage_cap`:
 *   what happens past the bundle (allow, cap at N extra orders, block new confirmations), default allow.
 * - billing_credits.currency: credit is spent only on invoices in its currency; existing credit is EGP.
 * - billing_coupons.currency: a fixed code's currency (null for a percent code; existing fixed codes are EGP, and a
 *   fixed code the previous release creates without one reads as EGP).
 */
return new class extends Migration
{
    private const string CURRENCIES = "('SAR', 'AED', 'USD')";

    public function up(): void
    {
        $currencies = self::CURRENCIES;
        DB::statement(<<<SQL
            create table if not exists billing_plan_prices (
                plan_key varchar(32) not null references billing_plans (key) on delete cascade,
                currency char(3) not null check (currency in {$currencies}),
                monthly_price bigint not null check (monthly_price between 0 and 100000000),
                overage_price integer not null check (overage_price between 0 and 100000),
                updated_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                primary key (plan_key, currency)
            )
            SQL);

        DB::statement("alter table billing_subscriptions add column if not exists currency char(3) not null default 'EGP'");
        DB::statement('alter table billing_subscriptions add column if not exists coupon_currency char(3)');
        DB::statement("alter table billing_subscriptions add column if not exists overage_mode varchar(8) not null default 'allow'");
        DB::statement('alter table billing_subscriptions add column if not exists overage_cap integer');
        DB::statement('alter table billing_subscriptions drop constraint if exists billing_subscriptions_overage_check');
        DB::statement(<<<'SQL'
            alter table billing_subscriptions add constraint billing_subscriptions_overage_check check (
                overage_mode in ('allow', 'cap', 'block')
                and (overage_mode <> 'cap' or overage_cap is not null)
                and (overage_cap is null or overage_cap between 0 and 10000000)
            )
            SQL);
        DB::statement("update billing_subscriptions set coupon_currency = 'EGP' where coupon_kind = 'fixed' and coupon_currency is null");

        DB::statement("alter table billing_credits add column if not exists currency char(3) not null default 'EGP'");
        DB::statement('create index if not exists billing_credits_currency_idx on billing_credits (workspace_id, currency)');

        DB::statement('alter table billing_coupons add column if not exists currency char(3)');
        DB::statement("update billing_coupons set currency = 'EGP' where kind = 'fixed' and currency is null");
    }

    public function down(): void
    {
        DB::statement('alter table billing_coupons drop column if exists currency');
        DB::statement('drop index if exists billing_credits_currency_idx');
        DB::statement('alter table billing_credits drop column if exists currency');
        DB::statement('alter table billing_subscriptions drop constraint if exists billing_subscriptions_overage_check');
        foreach (['overage_cap', 'overage_mode', 'coupon_currency', 'currency'] as $column) {
            DB::statement("alter table billing_subscriptions drop column if exists {$column}");
        }
        DB::statement('drop table if exists billing_plan_prices');
    }
};
