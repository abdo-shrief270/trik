<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Application\Plans;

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
 * today (its workspace currency when that is a plan currency, else `billing.fallback_currency`, USD; without the workspace's copy on this database,
 * its subscription currency). Workspaces with a paid (non-trial) subscription or a paid invoice are also locked.
 *
 * Safe while the previous release serves (the billing gate reads this table before confirmations and campaigns): not in
 * one transaction. The columns come in one ALTER (metadata only: nullable, no default), its ACCESS EXCLUSIVE wait capped
 * by lock_timeout (behind a long write the migration fails instead of queueing every reader behind it: run it again).
 * The check is added NOT VALID in that short step and validated in its own statement (SHARE UPDATE EXCLUSIVE: reads and
 * writes go on). The backfill runs in batches of 500 rows, each its own short transaction. Every step is safe to repeat.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string CURRENCIES = "('EGP', 'SAR', 'AED', 'USD')";

    private const int BATCH = 500;

    public function up(): void
    {
        $currencies = self::CURRENCIES;
        DB::transaction(function () use ($currencies): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement(<<<'SQL'
                alter table billing_subscriptions
                    add column if not exists billing_currency char(3),
                    add column if not exists billing_currency_country char(2),
                    add column if not exists billing_currency_locked_at timestamptz,
                    add column if not exists billing_currency_override char(3),
                    add column if not exists billing_currency_override_at timestamptz,
                    add column if not exists renewal_note jsonb
                SQL);
            if (DB::selectOne("select 1 as found from pg_constraint where conname = 'billing_subscriptions_billing_currency_check' and conrelid = 'billing_subscriptions'::regclass") === null) {
                DB::statement(<<<SQL
                    alter table billing_subscriptions add constraint billing_subscriptions_billing_currency_check check (
                        (billing_currency is null or billing_currency in {$currencies})
                        and (billing_currency_override is null or billing_currency_override in {$currencies})
                    ) not valid
                    SQL);
            }
        });
        // a separate step: scans the table without blocking reads or writes
        DB::statement('alter table billing_subscriptions validate constraint billing_subscriptions_billing_currency_check');

        // the currency each subscription is billed in today: its workspace currency when plans are priced in it, else
        // the fallback (`billing.fallback_currency`, USD); without the workspace's copy here, its own currency (EGP if
        // that isn't a plan currency either)
        $fallback = Plans::fallbackCurrency();
        do {
            $done = DB::affectingStatement(<<<SQL
                update billing_subscriptions s
                   set billing_currency = case
                           when x.ws_currency is null then case when s.currency in {$currencies} then s.currency else 'EGP' end
                           when x.ws_currency in {$currencies} then x.ws_currency
                           else ? end,
                       billing_currency_country = coalesce(x.ws_country, 'EG')
                  from (select b.id, upper(trim(w.currency)) as ws_currency, upper(trim(coalesce(w.country, 'EG'))) as ws_country
                          from billing_subscriptions b left join workspaces w on w.id = b.workspace_id
                         where b.billing_currency is null order by b.id limit ?) x
                 where s.id = x.id
                SQL, [$fallback, self::BATCH]);
        } while ($done > 0);

        // paid (a running paid term, or any paid invoice): locked, a country change no longer moves it
        do {
            $done = DB::affectingStatement(<<<'SQL'
                update billing_subscriptions s set billing_currency_locked_at = now()
                 where s.id in (select b.id from billing_subscriptions b
                                 where b.billing_currency_locked_at is null
                                   and (b.status in ('active', 'past_due')
                                        or exists (select 1 from billing_invoices i where i.workspace_id = b.workspace_id and i.status = 'paid'))
                                 order by b.id limit ?)
                SQL, [self::BATCH]);
        } while ($done > 0);
    }

    public function down(): void
    {
        DB::statement('alter table billing_subscriptions drop constraint if exists billing_subscriptions_billing_currency_check');
        foreach (['renewal_note', 'billing_currency_override_at', 'billing_currency_override', 'billing_currency_locked_at', 'billing_currency_country', 'billing_currency'] as $column) {
            DB::statement("alter table billing_subscriptions drop column if exists {$column}");
        }
    }
};
