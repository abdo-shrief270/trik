<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The billing currency follows the workspace's country, and Trik HQ can override it (#147, owner decision 2026-12-18).
 * Additive only: every column is nullable without a default (metadata-only), and the previous release, which never
 * reads them, keeps billing from the workspace currency until this release serves.
 *
 * - billing_subscriptions.billing_currency / billing_currency_country: the workspace's billing currency as pinned, and
 *   the country it was pinned for. Null, or pinned for another country than the workspace's now: the country decides
 *   (Egypt EGP, Saudi Arabia SAR, the UAE AED, else `billing.fallback_currency`). Set when a paid term starts or an
 *   invoice is paid (with `billing_currency_locked_at`: from then on a country change no longer moves it), and by this
 *   backfill (for the workspace's country today: a trial's later country change still moves it).
 * - billing_currency_locked_at: when the currency was locked (the first paid term or paid invoice). Before that, a
 *   country change moves the billing currency.
 * - billing_currency_override / billing_currency_override_at: Trik HQ's per-workspace override (one of the plan
 *   currencies); it wins over everything and applies from the next renewal (a running paid term keeps its currency).
 * - renewal_note: why the last renewal didn't do what was pending (a downgrade to a plan not sold in the billing
 *   currency is kept on the current plan, #590 follow-up), shown in the billing summary until the next plan choice.
 *
 * Backfill (no surprise change for anyone): every existing subscription is pinned to the currency it is billed in
 * today (its workspace currency when that is a plan currency, else USD; without the workspace's copy on this database,
 * its subscription currency). Workspaces with a paid (non-trial) subscription or a paid invoice are also locked.
 */
return new class extends Migration
{
    private const string CURRENCIES = "('EGP', 'SAR', 'AED', 'USD')";

    public function up(): void
    {
        $currencies = self::CURRENCIES;
        DB::statement('alter table billing_subscriptions add column if not exists billing_currency char(3)');
        DB::statement('alter table billing_subscriptions add column if not exists billing_currency_country char(2)');
        DB::statement('alter table billing_subscriptions add column if not exists billing_currency_locked_at timestamptz');
        DB::statement('alter table billing_subscriptions add column if not exists billing_currency_override char(3)');
        DB::statement('alter table billing_subscriptions add column if not exists billing_currency_override_at timestamptz');
        DB::statement('alter table billing_subscriptions add column if not exists renewal_note jsonb');
        DB::statement('alter table billing_subscriptions drop constraint if exists billing_subscriptions_billing_currency_check');
        DB::statement(<<<SQL
            alter table billing_subscriptions add constraint billing_subscriptions_billing_currency_check check (
                (billing_currency is null or billing_currency in {$currencies})
                and (billing_currency_override is null or billing_currency_override in {$currencies})
            ) not valid
            SQL);
        DB::statement('alter table billing_subscriptions validate constraint billing_subscriptions_billing_currency_check');

        // the currency each subscription is billed in today: its workspace currency when plans are priced in it, else USD
        DB::statement(<<<SQL
            update billing_subscriptions s
               set billing_currency = case when upper(trim(w.currency)) in {$currencies} then upper(trim(w.currency)) else 'USD' end,
                   billing_currency_country = upper(trim(coalesce(w.country, 'EG')))
              from workspaces w
             where w.id = s.workspace_id and s.billing_currency is null
            SQL);
        DB::statement(<<<SQL
            update billing_subscriptions set billing_currency = case when currency in {$currencies} then currency else 'EGP' end,
                   billing_currency_country = 'EG'
             where billing_currency is null
            SQL);
        DB::statement(<<<'SQL'
            update billing_subscriptions s set billing_currency_locked_at = now()
             where s.billing_currency_locked_at is null
               and (s.status in ('active', 'past_due')
                    or exists (select 1 from billing_invoices i where i.workspace_id = s.workspace_id and i.status = 'paid'))
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table billing_subscriptions drop constraint if exists billing_subscriptions_billing_currency_check');
        foreach (['renewal_note', 'billing_currency_override_at', 'billing_currency_override', 'billing_currency_locked_at', 'billing_currency_country', 'billing_currency'] as $column) {
            DB::statement("alter table billing_subscriptions drop column if exists {$column}");
        }
    }
};
