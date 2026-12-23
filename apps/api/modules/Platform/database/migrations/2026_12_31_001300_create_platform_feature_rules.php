<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Feature flags v2 (FLAGS.md): who gets each feature, decided in Trik HQ. Registry tables like `workspace_features` (no
 * row-level security): platform configuration, written only by staff, read by the resolver (App\Support\Features)
 * through a cache. Empty tables change nothing: a feature without a rule follows today's rules (overrides, the lab,
 * config). Additive: the previous release never reads them; it keeps reading `workspace_features` and ignores `ends_at`.
 *
 *  - platform_feature_rules: one row per feature HQ manages: its stage label, what sellers see without it, the expected
 *    date of a "coming soon", a pause and the emergency off;
 *  - platform_feature_changes: who gets it (state, plans, percent), as a timeline: a change made now, at a date, or one
 *    per step. Dates are evaluated when read; the scheduler only writes the audit entry and the notices (`noted_at`);
 *  - platform_feature_picks: picked customers (on any plan, outside the percent steps);
 *  - platform_feature_controls: "pause all releases" (one row);
 *  - workspace_features.ends_at: an override's optional end.
 */
return new class extends Migration
{
    public function up(): void
    {
        // behind a long transaction on a referenced table this fails (run it again) instead of queueing every reader
        DB::statement("set local lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            create table if not exists platform_feature_rules (
                feature varchar(40) primary key check (feature ~ '^[a-z_]{1,40}$'),
                stage varchar(16) check (stage in ('internal', 'pilot', 'beta', 'live')),
                seller_view varchar(16) not null default 'hidden' check (seller_view in ('hidden', 'locked', 'coming_soon')),
                expected_at timestamptz,
                paused_at timestamptz,
                paused_reason varchar(500),
                emergency_at timestamptz,
                emergency_reason varchar(500),
                emergency_by uuid references users (id) on delete set null,
                updated_by uuid references users (id) on delete set null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement(<<<'SQL'
            create table if not exists platform_feature_changes (
                id uuid primary key,
                feature varchar(40) not null references platform_feature_rules (feature) on delete cascade,
                at timestamptz not null,
                scheduled boolean not null,
                state varchar(16) check (state in ('default', 'off', 'picked', 'plans', 'everyone')),
                plans jsonb check (plans is null or jsonb_typeof(plans) = 'array'),
                percent smallint check (percent between 0 and 100),
                status varchar(16) not null default 'active' check (status in ('active', 'cancelled')),
                reason varchar(500) not null,
                created_by uuid references users (id) on delete set null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                noted_at timestamptz,
                check (state is not null or plans is not null or percent is not null)
            )
            SQL);
        DB::statement('create index if not exists platform_feature_changes_feature_idx on platform_feature_changes (feature, at)');
        DB::statement("create index if not exists platform_feature_changes_due_idx on platform_feature_changes (at) where noted_at is null and status = 'active'");
        DB::statement(<<<'SQL'
            create table if not exists platform_feature_picks (
                feature varchar(40) not null check (feature ~ '^[a-z_]{1,40}$'),
                workspace_id uuid not null references workspaces (id) on delete cascade,
                reason varchar(500) not null,
                added_by uuid references users (id) on delete set null,
                added_at timestamptz not null default now(),
                primary key (feature, workspace_id)
            )
            SQL);
        DB::statement('create index if not exists platform_feature_picks_workspace_idx on platform_feature_picks (workspace_id)');
        DB::statement(<<<'SQL'
            create table if not exists platform_feature_controls (
                id smallint primary key default 1 check (id = 1),
                releases_paused_at timestamptz,
                paused_reason varchar(500),
                paused_by uuid references users (id) on delete set null,
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('alter table workspace_features add column if not exists ends_at timestamptz');
        DB::statement('create index if not exists workspace_features_ends_idx on workspace_features (ends_at) where ends_at is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists workspace_features_ends_idx');
        DB::statement('alter table workspace_features drop column if exists ends_at');
        foreach (['platform_feature_controls', 'platform_feature_picks', 'platform_feature_changes', 'platform_feature_rules'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
