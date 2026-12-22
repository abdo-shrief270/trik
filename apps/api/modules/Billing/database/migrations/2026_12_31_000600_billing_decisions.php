<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Billing decisions (owner, 2026-12-21) and #591 follow-ups. Additive only: the previous release never reads either.
 *
 * - billing_currency_overrides (shard, row-level security): Trik HQ's billing-currency override for a workspace that has
 *   no subscription yet. Setting it no longer starts a trial; the subscription takes it when it starts
 *   (Subscriptions::ensure) and the row is then removed.
 * - billing_usage.gate: what the overage setting decided for that order's confirmation (`allowed`, `blocked`; null: not
 *   decided, e.g. allow, the trial, or an order that isn't sent for confirmation). The cap's decision counts only the
 *   orders decided before it (and the undecided ones that entered Trik before it), so two orders at the boundary can't
 *   both be held back while the cap still has room; held-back orders are not billed.
 *
 * Safe while the previous release serves: not in one transaction. The column is nullable without a default (metadata
 * only), its ACCESS EXCLUSIVE wait capped by lock_timeout; the check comes NOT VALID and is validated in its own
 * statement (reads and writes go on). Every step is safe to repeat.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists billing_currency_overrides (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                currency char(3) not null check (currency in ('EGP', 'SAR', 'AED', 'USD')),
                set_at timestamptz not null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        RowLevelSecurity::enable('billing_currency_overrides');

        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table billing_usage add column if not exists gate varchar(8)');
            if (DB::selectOne("select 1 as found from pg_constraint where conname = 'billing_usage_gate_check' and conrelid = 'billing_usage'::regclass") === null) {
                DB::statement("alter table billing_usage add constraint billing_usage_gate_check check (gate is null or gate in ('allowed', 'blocked')) not valid");
            }
        });
        DB::statement('alter table billing_usage validate constraint billing_usage_gate_check');
    }

    public function down(): void
    {
        DB::statement('alter table billing_usage drop constraint if exists billing_usage_gate_check');
        DB::statement('alter table billing_usage drop column if exists gate');
        DB::statement('drop table if exists billing_currency_overrides');
    }
};
