<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Billing (#147–#153, #149, #292). Every table here is a workspace's data, on its shard (ADR 0015), under row-level
 * security. Money is bigint piastres. The plan catalogue is config (`billing.plans`), so nothing references it.
 *
 * - billing_subscriptions: one per workspace (plans stay per workspace, ADR 0012). `period_*` is the monthly usage
 *   period number `cycle` counted from `anchor_at` (so a seller who started on the 31st is billed on the last day of
 *   shorter months and on the 31st again after), `term_ends_at` the end of the paid term (a month, or a year). A coupon's terms are
 *   copied onto it when redeemed (the coupon itself is on the catalog).
 * - billing_usage: the meter (#152). One row per processed order, primary key (workspace, order): counting is
 *   idempotent whatever replays or backfills deliver. No foreign key to the order: a deleted order stays counted.
 * - billing_invoices: issued invoices (numbered on the catalog's sequence), lines as jsonb. `idempotency_key` makes
 *   the cycle's invoice for a period unique however many times the cycle runs.
 * - billing_payments: each attempt through a gateway (checkout or a charge of a saved method).
 * - billing_payment_methods: the gateway's token for a saved card or wallet (encrypted, #362), never card numbers.
 * - billing_credits: the credit ledger (positive: granted by staff; negative: applied to an invoice).
 * - billing_data_exports: the whole-workspace export on exit (#153).
 * People (`requested_by`, `created_by`) are users.id in the catalog: no foreign key from a shard table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table billing_subscriptions (
                id uuid primary key,
                workspace_id uuid not null unique references workspaces (id) on delete cascade,
                plan varchar(32) not null,
                interval varchar(8) not null default 'month' check (interval in ('month', 'year')),
                status varchar(16) not null check (status in ('trialing', 'active', 'past_due', 'cancelled', 'expired')),
                plan_chosen_at timestamptz,
                trial_ends_at timestamptz,
                trial_included_orders integer not null default 0,
                trial_reminders_sent smallint not null default 0,
                anchor_at timestamptz not null,
                cycle integer not null default 0,
                period_start timestamptz not null,
                period_end timestamptz not null,
                term_ends_at timestamptz not null,
                pending_plan varchar(32),
                pending_interval varchar(8) check (pending_interval in ('month', 'year')),
                cancel_at_period_end boolean not null default false,
                cancelled_at timestamptz,
                ended_at timestamptz,
                past_due_since timestamptz,
                next_retry_at timestamptz,
                retries smallint not null default 0,
                coupon_code varchar(40),
                coupon_kind varchar(8) check (coupon_kind in ('percent', 'fixed')),
                coupon_value integer,
                coupon_cycles_left integer,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                check (period_end > period_start)
            )
            SQL);
        RowLevelSecurity::enable('billing_subscriptions');

        DB::statement(<<<'SQL'
            create table billing_usage (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                order_id uuid not null,
                counted_at timestamptz not null,
                primary key (workspace_id, order_id)
            )
            SQL);
        DB::statement('create index billing_usage_period_idx on billing_usage (workspace_id, counted_at)');
        RowLevelSecurity::enable('billing_usage');

        DB::statement(<<<'SQL'
            create table billing_invoices (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                number varchar(32) not null unique,
                kind varchar(16) not null check (kind in ('subscription', 'start', 'proration', 'overage')),
                status varchar(16) not null check (status in ('open', 'paid', 'void', 'uncollectible')),
                currency char(3) not null,
                plan varchar(32) not null,
                interval varchar(8) not null,
                period_start timestamptz not null,
                period_end timestamptz not null,
                lines jsonb not null default '[]',
                subtotal bigint not null,
                discount bigint not null default 0,
                tax_rate_basis_points integer not null default 0,
                tax bigint not null default 0,
                total bigint not null,
                credit_applied bigint not null default 0,
                amount_due bigint not null,
                billing_contact jsonb,
                idempotency_key varchar(120) not null,
                issued_at timestamptz not null,
                due_at timestamptz not null,
                paid_at timestamptz,
                voided_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (workspace_id, idempotency_key),
                check (subtotal >= 0 and discount >= 0 and tax >= 0 and total >= 0 and credit_applied >= 0 and amount_due >= 0)
            )
            SQL);
        DB::statement('create index billing_invoices_workspace_idx on billing_invoices (workspace_id, issued_at desc, id desc)');
        DB::statement("create index billing_invoices_open_idx on billing_invoices (workspace_id) where status = 'open'");
        RowLevelSecurity::enable('billing_invoices');

        DB::statement(<<<'SQL'
            create table billing_payments (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                invoice_id uuid not null references billing_invoices (id) on delete cascade,
                gateway varchar(16) not null,
                method varchar(16) not null check (method in ('checkout', 'saved')),
                status varchar(16) not null check (status in ('pending', 'paid', 'failed')),
                amount bigint not null check (amount > 0),
                currency char(3) not null,
                reference varchar(120),
                checkout_url text,
                failure_code varchar(64),
                failure_message varchar(255),
                completed_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index billing_payments_invoice_idx on billing_payments (workspace_id, invoice_id)');
        DB::statement('create unique index billing_payments_reference_idx on billing_payments (gateway, reference) where reference is not null');
        RowLevelSecurity::enable('billing_payments');

        DB::statement(<<<'SQL'
            create table billing_payment_methods (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                gateway varchar(16) not null,
                token text not null,
                brand varchar(32),
                last4 varchar(4),
                expires varchar(7),
                is_default boolean not null default false,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index billing_payment_methods_workspace_idx on billing_payment_methods (workspace_id)');
        RowLevelSecurity::enable('billing_payment_methods');

        DB::statement(<<<'SQL'
            create table billing_credits (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                amount bigint not null check (amount <> 0),
                reason varchar(500) not null,
                invoice_id uuid references billing_invoices (id) on delete set null,
                created_by uuid,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index billing_credits_workspace_idx on billing_credits (workspace_id, created_at desc)');
        RowLevelSecurity::enable('billing_credits');

        DB::statement(<<<'SQL'
            create table billing_data_exports (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                requested_by uuid not null,
                status varchar(16) not null check (status in ('queued', 'running', 'ready', 'failed', 'expired')),
                disk varchar(32) not null,
                path varchar(255),
                size bigint,
                counts jsonb,
                error varchar(255),
                ready_at timestamptz,
                expires_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index billing_data_exports_workspace_idx on billing_data_exports (workspace_id, created_at desc)');
        RowLevelSecurity::enable('billing_data_exports');

        // the gateway's webhook names our payment, before any workspace is known: ids only (ShardRouter asks each shard)
        DB::statement(<<<'SQL'
            create or replace function billing_payment_workspace(p_payment uuid)
            returns uuid
            language sql stable security definer set search_path = pg_catalog, public
            as $$ select p.workspace_id from billing_payments p where p.id = p_payment $$
            SQL);
        DB::statement('revoke all on function billing_payment_workspace(uuid) from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function billing_payment_workspace(uuid) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists billing_payment_workspace(uuid)');
        foreach (['billing_data_exports', 'billing_credits', 'billing_payment_methods', 'billing_payments', 'billing_invoices', 'billing_usage', 'billing_subscriptions'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
