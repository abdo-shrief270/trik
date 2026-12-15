<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contacts core (#73, #72, #79, #77, #55, #78):
 *  - contacts_contacts gets the profile fields (email, language, custom attributes), the block (#72) and the manual
 *    risk flag (#79). Nullable columns and a constant default: adding them rewrites nothing.
 *  - contacts_attributes: the workspace's custom attribute schema (text, number, date, select).
 *  - contacts_events: the contact's own activity (profile edits, block, flag, import), append-only, for the timeline.
 *  - contacts_imports / contacts_exports: CSV imports and exports (the files live on a disk, not here).
 * Team members (`*_by`, `actor_id`, `requested_by`) are users.id in the catalog: no foreign key (ADR 0015).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table contacts_contacts
                add column if not exists email varchar(254),
                add column if not exists language varchar(8),
                add column if not exists attributes jsonb not null default '{}',
                add column if not exists blocked_at timestamptz,
                add column if not exists blocked_by uuid,
                add column if not exists blocked_reason varchar(500),
                add column if not exists flagged_at timestamptz,
                add column if not exists flagged_by uuid,
                add column if not exists flag_reason varchar(500)
            SQL);
        // the blocked list (?blocked=1) and the inbox's "leave blocked contacts out": a few rows per workspace
        DB::statement('create index if not exists contacts_contacts_blocked_idx on contacts_contacts (workspace_id, created_at desc, id desc) where blocked_at is not null');

        DB::statement(<<<'SQL'
            create table contacts_attributes (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                key varchar(40) not null,
                label varchar(80) not null,
                type varchar(10) not null check (type in ('text', 'number', 'date', 'select')),
                options jsonb not null default '[]',
                position smallint not null default 0,
                created_at timestamptz,
                updated_at timestamptz,
                unique (workspace_id, key)
            )
            SQL);
        RowLevelSecurity::enable('contacts_attributes');

        DB::statement(<<<'SQL'
            create table contacts_events (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                type varchar(24) not null,
                actor_id uuid,
                data jsonb,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index contacts_events_contact_idx on contacts_events (contact_id, created_at desc, id desc)');
        RowLevelSecurity::enable('contacts_events');

        DB::statement(<<<'SQL'
            create table contacts_imports (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                requested_by uuid,
                status varchar(10) not null check (status in ('queued', 'running', 'done', 'failed')),
                options jsonb not null default '{}',
                disk varchar(40),
                path varchar(255),
                report jsonb,
                error varchar(255),
                finished_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index contacts_imports_list_idx on contacts_imports (workspace_id, created_at desc)');
        RowLevelSecurity::enable('contacts_imports');

        DB::statement(<<<'SQL'
            create table contacts_exports (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                requested_by uuid not null,
                status varchar(10) not null check (status in ('queued', 'running', 'ready', 'failed', 'expired')),
                filters jsonb not null default '{}',
                disk varchar(40) not null,
                path varchar(255),
                size bigint,
                rows integer,
                error varchar(255),
                ready_at timestamptz,
                expires_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index contacts_exports_list_idx on contacts_exports (workspace_id, created_at desc)');
        DB::statement("create index contacts_exports_expiry_idx on contacts_exports (expires_at) where status = 'ready'");
        RowLevelSecurity::enable('contacts_exports');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement(sprintf('revoke update, delete on table contacts_events from "%s"', $role));
        }
    }

    public function down(): void
    {
        foreach (['contacts_exports', 'contacts_imports', 'contacts_events', 'contacts_attributes'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('drop index if exists contacts_contacts_blocked_idx');
        DB::statement('alter table contacts_contacts drop column if exists email, drop column if exists language, drop column if exists attributes,
            drop column if exists blocked_at, drop column if exists blocked_by, drop column if exists blocked_reason,
            drop column if exists flagged_at, drop column if exists flagged_by, drop column if exists flag_reason');
    }
};
