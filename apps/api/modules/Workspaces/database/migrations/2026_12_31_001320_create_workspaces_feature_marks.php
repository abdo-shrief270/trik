<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Feature flags v2, the seller's side (FLAGS.md, "What sellers get"): per workspace and person, which new features
 * someone has seen, "tell me when it's ready", "ask the owner to upgrade", and the features an owner hides from the
 * team (display only: nothing stops). On the catalog next to the membership it belongs to, with row-level security.
 *  - kind `seen`, `notify`, `upgrade`: one row per person (user_id set); `notified_at` when the notice went out;
 *  - kind `hidden`: one row per workspace (user_id null), set by an owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists workspaces_feature_marks (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid references users (id) on delete cascade,
                feature varchar(40) not null check (feature ~ '^[a-z_]{1,40}$'),
                kind varchar(16) not null check (kind in ('seen', 'notify', 'upgrade', 'hidden')),
                created_at timestamptz not null default now(),
                notified_at timestamptz,
                check ((kind = 'hidden') = (user_id is null))
            )
            SQL);
        DB::statement('create unique index if not exists workspaces_feature_marks_unique on workspaces_feature_marks (workspace_id, feature, kind, user_id) nulls not distinct');
        DB::statement("create index if not exists workspaces_feature_marks_waiting_idx on workspaces_feature_marks (feature) where kind = 'notify' and notified_at is null");
        RowLevelSecurity::enable('workspaces_feature_marks');
    }

    public function down(): void
    {
        DB::statement('drop table if exists workspaces_feature_marks');
    }
};
