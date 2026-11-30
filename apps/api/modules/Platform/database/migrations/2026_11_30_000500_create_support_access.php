<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Support access (A3, #428, ADR 0013 §6.1) and internal notes (#429).
 *
 *  - support_access_grants: the seller lets Trik support see their workspace, for 1 hour, 24 hours or 7 days, view
 *    only or view and act. At most one is active per workspace (a new one replaces it). Tenant data: row-level security.
 *  - support_access_requests: a link Trik support sends ("may we look?"), which opens the grant screen prefilled.
 *    Only the token's hash is stored; it expires after 48 hours and works once. Tenant data: row-level security.
 *  - platform_notes: staff-only notes on a workspace or a user (who called, what was promised). Registry table:
 *    never shown to sellers.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table support_access_requests (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                token_hash char(64) not null unique,
                mode varchar(8) not null check (mode in ('view', 'act')),
                duration varchar(4) not null check (duration in ('1h', '24h', '7d')),
                message varchar(300),
                requested_by uuid,
                requested_by_name varchar(120) not null,
                expires_at timestamptz not null,
                used_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index support_access_requests_workspace on support_access_requests (workspace_id, created_at desc)');
        RowLevelSecurity::enable('support_access_requests');

        DB::statement(<<<'SQL'
            create table support_access_grants (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                mode varchar(8) not null check (mode in ('view', 'act')),
                granted_by uuid references users (id) on delete set null,
                request_id uuid references support_access_requests (id) on delete set null,
                expires_at timestamptz not null,
                revoked_at timestamptz,
                revoked_by uuid references users (id) on delete set null,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index support_access_grants_workspace on support_access_grants (workspace_id, created_at desc)');
        DB::statement('create unique index support_access_grants_one_active on support_access_grants (workspace_id) where revoked_at is null');
        RowLevelSecurity::enable('support_access_grants');

        DB::statement(<<<'SQL'
            create table platform_notes (
                id uuid primary key,
                subject_type varchar(16) not null check (subject_type in ('workspace', 'user')),
                subject_id uuid not null,
                body varchar(4000) not null,
                author_id uuid references users (id) on delete set null,
                author_email varchar(255) not null,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index platform_notes_subject on platform_notes (subject_type, subject_id, created_at desc)');
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_notes');
        DB::statement('drop table if exists support_access_grants');
        DB::statement('drop table if exists support_access_requests');
    }
};
