<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Feature flags per workspace (#422), set by staff in Trik HQ: an override (on or off) over config trik.features.*.
 * A registry table like `workspaces` (no row-level security): it's platform configuration, not tenant data. Sellers
 * never read or write it over HTTP; the feature middleware reads it for the active workspace, through a cache.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table workspace_features (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                feature varchar(40) not null,
                enabled boolean not null,
                reason varchar(500) not null,
                updated_by uuid references users (id) on delete set null,
                updated_at timestamptz not null default now(),
                primary key (workspace_id, feature)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists workspace_features');
    }
};
