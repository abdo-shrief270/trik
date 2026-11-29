<?php

declare(strict_types=1);

use App\Support\Database\MonthlyPartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Platform\Infrastructure\AuditLockdown;

/**
 * Platform administration (ADR 0013).
 *  - platform_admins          staff registry (no RLS: not tenant data). Granted only by `trik:staff`, never over HTTP.
 *  - platform_audit_events    every admin request and action, monthly partitions, kept 2 years. Append-only: the app
 *                             role may insert and read, never update or delete (old partitions are dropped by the
 *                             owner connection in `platform:maintain`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_admins (
                id uuid primary key,
                user_id uuid not null references users (id) on delete cascade,
                role varchar(20) not null,
                granted_by varchar(255) not null,
                note varchar(500),
                granted_at timestamptz not null default now(),
                revoked_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        // one active role per person; revoked rows stay as history
        DB::statement('create unique index platform_admins_active_unique on platform_admins (user_id) where revoked_at is null');

        DB::statement(<<<'SQL'
            create table platform_audit_events (
                id uuid not null,
                at timestamptz not null default now(),
                staff_user_id uuid,
                actor varchar(255) not null,
                action varchar(80) not null,
                target_type varchar(40),
                target_id varchar(64),
                workspace_id uuid,
                organization_id uuid,
                impersonation_id uuid,
                reason varchar(1000),
                request jsonb not null default '{}'::jsonb,
                data jsonb not null default '{}'::jsonb,
                primary key (id, at)
            ) partition by range (at)
            SQL);
        DB::statement('create index platform_audit_events_at_idx on platform_audit_events (at desc, id desc)');
        DB::statement('create index platform_audit_events_staff_idx on platform_audit_events (staff_user_id, at desc)');
        DB::statement('create index platform_audit_events_workspace_idx on platform_audit_events (workspace_id, at desc) where workspace_id is not null');
        MonthlyPartitions::ensure('platform_audit_events', now(), 3);
        AuditLockdown::apply(); // parent and every partition: insert and read only
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_audit_events');
        DB::statement('drop table if exists platform_admins');
    }
};
