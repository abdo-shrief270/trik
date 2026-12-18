<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moving a workspace to another organization (#373, ADR 0012 phase 2): the source organization's owner asks, the
 * target's owner accepts (or declines), within 7 days. A catalog registry like the organizations themselves (no
 * row-level security: only the two organizations' owners reach it through `/v1/organization/transfers`). At most one
 * pending transfer per workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists workspaces_transfers (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                from_organization_id uuid not null references workspaces_organizations (id) on delete cascade,
                to_organization_id uuid not null references workspaces_organizations (id) on delete cascade,
                memberships varchar(6) not null check (memberships in ('keep', 'remove')),
                status varchar(10) not null default 'pending' check (status in ('pending', 'accepted', 'declined', 'cancelled', 'expired')),
                requested_by uuid references users (id) on delete set null,
                decided_by uuid references users (id) on delete set null,
                expires_at timestamptz not null,
                decided_at timestamptz,
                created_at timestamptz not null default now(),
                check (from_organization_id <> to_organization_id)
            )
            SQL);
        DB::statement("create unique index if not exists workspaces_transfers_pending_idx on workspaces_transfers (workspace_id) where status = 'pending'");
        DB::statement('create index if not exists workspaces_transfers_from_idx on workspaces_transfers (from_organization_id, created_at desc)');
        DB::statement('create index if not exists workspaces_transfers_to_idx on workspaces_transfers (to_organization_id, created_at desc)');
    }

    public function down(): void
    {
        Schema::dropIfExists('workspaces_transfers');
    }
};
