<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Per-account limit overrides (#424), set by staff in Trik HQ over config trik.limits.*: one row per workspace or
 * organization and limit key, with the reason and who set it. A registry table like `workspace_features` (catalog,
 * no row-level security, not mirrored on shards): platform configuration, never read or written by sellers.
 * App\Support\Limits\AccountLimits reads it through a cache.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_limit_overrides (
                id uuid primary key,
                workspace_id uuid references workspaces (id) on delete cascade,
                organization_id uuid references workspaces_organizations (id) on delete cascade,
                key varchar(60) not null,
                value integer not null check (value >= 0),
                reason varchar(500) not null,
                updated_by uuid references users (id) on delete set null,
                updated_at timestamptz not null default now(),
                check (num_nonnulls(workspace_id, organization_id) = 1)
            )
            SQL);
        DB::statement('create unique index platform_limit_overrides_workspace_key on platform_limit_overrides (workspace_id, key) where workspace_id is not null');
        DB::statement('create unique index platform_limit_overrides_organization_key on platform_limit_overrides (organization_id, key) where organization_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_limit_overrides');
    }
};
