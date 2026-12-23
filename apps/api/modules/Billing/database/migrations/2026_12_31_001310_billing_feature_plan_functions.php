<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Feature flags v2 (FLAGS.md): features sold by plan need the plan a workspace is on, read by the resolver outside
 * the workspace (the "feature:" gate, jobs, Trik HQ's counts). Two narrow SECURITY DEFINER functions on every
 * database (billing_subscriptions is on the workspace's shard): the workspace id, the plan key (`trial` during the
 * trial), the trial's end and the current term's end; nothing else of the subscription. Only a running subscription
 * (trialing, active, past due) has a plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function billing_feature_plan(p_workspace uuid)
            returns table (plan varchar, until timestamptz, period_end timestamptz)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select case when s.status = 'trialing' then 'trial'::varchar else s.plan end,
                       case when s.status = 'trialing' then s.trial_ends_at end,
                       s.period_end
                from billing_subscriptions s
                where s.workspace_id = p_workspace and s.status in ('trialing', 'active', 'past_due')
            $$
            SQL);
        DB::statement(<<<'SQL'
            create or replace function billing_feature_plans()
            returns table (workspace_id uuid, plan varchar, until timestamptz, period_end timestamptz)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select s.workspace_id,
                       case when s.status = 'trialing' then 'trial'::varchar else s.plan end,
                       case when s.status = 'trialing' then s.trial_ends_at end,
                       s.period_end
                from billing_subscriptions s
                where s.status in ('trialing', 'active', 'past_due')
            $$
            SQL);
        DB::statement('revoke all on function billing_feature_plan(uuid) from public');
        DB::statement('revoke all on function billing_feature_plans() from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function billing_feature_plan(uuid) to \"{$role}\"");
            DB::statement("grant execute on function billing_feature_plans() to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists billing_feature_plans()');
        DB::statement('drop function if exists billing_feature_plan(uuid)');
    }
};
