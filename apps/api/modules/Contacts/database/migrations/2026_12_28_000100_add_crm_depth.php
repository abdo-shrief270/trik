<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CRM depth (WP27):
 *  - contacts_segments: saved dynamic segments (#75, #124), a validated filter definition (jsonb) compiled to SQL when
 *    counted or read; `deleted_at` hides one from the list while campaigns and automations that name it keep working.
 *  - contacts_pipeline_stages, contacts_lost_reasons, contacts_deals: the sales pipeline (#270) and lost reasons (#271).
 *  - contacts_tasks: follow-ups with an owner, a due time and a reminder (#272).
 *  - contacts_duplicates: suspected duplicate pairs found by the scan (#273), `contact_a < contact_b`, with the team's
 *    decision (dismissed pairs are never suggested again).
 *  - contacts_merges: each merge (#273, #236) with what it moved, so it can be undone within the window.
 *  - contacts_contacts.merged_into_id / merged_at: a merged contact stays (its consent ledger and timeline are
 *    append-only) but is hidden; its phone resolves to the contact it was merged into. No foreign key and nullable
 *    columns without a default: adding them rewrites nothing on a big table (its partial index is built concurrently
 *    by the next migration).
 * Team members (`owner_id`, `*_by`) are users.id in the catalog: no foreign key (ADR 0015). New tables only otherwise:
 * the previous release never reads them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table contacts_contacts add column if not exists merged_into_id uuid, add column if not exists merged_at timestamptz');

        DB::statement(<<<'SQL'
            create table contacts_segments (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(80) not null,
                description varchar(500),
                definition jsonb not null,
                last_count integer,
                counted_at timestamptz,
                created_by uuid,
                updated_by uuid,
                deleted_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index contacts_segments_name_idx on contacts_segments (workspace_id, lower(name)) where deleted_at is null');
        RowLevelSecurity::enable('contacts_segments');

        DB::statement(<<<'SQL'
            create table contacts_pipeline_stages (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                key varchar(20),
                name varchar(60) not null,
                kind varchar(4) not null check (kind in ('open', 'won', 'lost')),
                position smallint not null default 0,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index contacts_pipeline_stages_ws_idx on contacts_pipeline_stages (workspace_id, position)');
        RowLevelSecurity::enable('contacts_pipeline_stages');

        DB::statement(<<<'SQL'
            create table contacts_lost_reasons (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                label varchar(80) not null,
                position smallint not null default 0,
                archived_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index contacts_lost_reasons_ws_idx on contacts_lost_reasons (workspace_id, position)');
        RowLevelSecurity::enable('contacts_lost_reasons');

        DB::statement(<<<'SQL'
            create table contacts_deals (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                stage_id uuid not null references contacts_pipeline_stages (id) on delete restrict,
                title varchar(160) not null,
                value bigint not null default 0 check (value >= 0),
                currency char(3) not null default 'EGP',
                status varchar(4) not null default 'open' check (status in ('open', 'won', 'lost')),
                owner_id uuid,
                conversation_id uuid references inbox_conversations (id) on delete set null,
                order_id uuid references orders_orders (id) on delete set null,
                lost_reason_id uuid references contacts_lost_reasons (id) on delete set null,
                lost_note varchar(500),
                expected_close_on date,
                stage_entered_at timestamptz not null default now(),
                closed_at timestamptz,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz,
                check (status <> 'lost' or closed_at is not null),
                check (lost_reason_id is null or status = 'lost')
            )
            SQL);
        DB::statement('create index contacts_deals_board_idx on contacts_deals (workspace_id, stage_id, stage_entered_at desc, id desc)');
        DB::statement('create index contacts_deals_contact_idx on contacts_deals (contact_id, created_at desc)');
        DB::statement('create index contacts_deals_closed_idx on contacts_deals (workspace_id, closed_at) where closed_at is not null');
        DB::statement('create index contacts_deals_conversation_idx on contacts_deals (conversation_id) where conversation_id is not null');
        RowLevelSecurity::enable('contacts_deals');

        DB::statement(<<<'SQL'
            create table contacts_tasks (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                title varchar(200) not null,
                notes varchar(2000),
                due_at timestamptz not null,
                remind_at timestamptz,
                reminded_at timestamptz,
                owner_id uuid not null,
                contact_id uuid references contacts_contacts (id) on delete cascade,
                conversation_id uuid references inbox_conversations (id) on delete set null,
                deal_id uuid references contacts_deals (id) on delete set null,
                status varchar(10) not null default 'open' check (status in ('open', 'done', 'cancelled')),
                completed_at timestamptz,
                completed_by uuid,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        // open tasks by due time (overdue first), per owner and for everyone; the reminder tick; a customer's tasks
        DB::statement('create index contacts_tasks_owner_idx on contacts_tasks (workspace_id, owner_id, status, due_at, id)');
        DB::statement('create index contacts_tasks_due_idx on contacts_tasks (workspace_id, status, due_at, id)');
        DB::statement("create index contacts_tasks_remind_idx on contacts_tasks (remind_at) where status = 'open' and reminded_at is null");
        DB::statement('create index contacts_tasks_contact_idx on contacts_tasks (contact_id, due_at) where contact_id is not null');
        DB::statement('create index contacts_tasks_conversation_idx on contacts_tasks (conversation_id) where conversation_id is not null');
        RowLevelSecurity::enable('contacts_tasks');

        DB::statement(<<<'SQL'
            create table contacts_duplicates (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_a uuid not null references contacts_contacts (id) on delete cascade,
                contact_b uuid not null references contacts_contacts (id) on delete cascade,
                reasons jsonb not null default '[]',
                score smallint not null,
                status varchar(10) not null default 'open' check (status in ('open', 'dismissed', 'merged')),
                decided_by uuid,
                decided_at timestamptz,
                found_at timestamptz not null default now(),
                check (contact_a < contact_b),
                unique (workspace_id, contact_a, contact_b)
            )
            SQL);
        DB::statement('create index contacts_duplicates_list_idx on contacts_duplicates (workspace_id, status, score desc, id)');
        DB::statement('create index contacts_duplicates_b_idx on contacts_duplicates (contact_b)');
        RowLevelSecurity::enable('contacts_duplicates');

        DB::statement(<<<'SQL'
            create table contacts_merges (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                target_id uuid not null references contacts_contacts (id) on delete cascade,
                source_id uuid not null references contacts_contacts (id) on delete cascade,
                filled jsonb not null default '{}',
                moved jsonb not null default '{}',
                merged_by uuid,
                undo_until timestamptz not null,
                undone_at timestamptz,
                undone_by uuid,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index contacts_merges_list_idx on contacts_merges (workspace_id, created_at desc, id desc)');
        DB::statement('create index contacts_merges_target_idx on contacts_merges (target_id)');
        DB::statement('create index contacts_merges_source_idx on contacts_merges (source_id)');
        RowLevelSecurity::enable('contacts_merges');
    }

    public function down(): void
    {
        foreach (['contacts_merges', 'contacts_duplicates', 'contacts_tasks', 'contacts_deals', 'contacts_lost_reasons', 'contacts_pipeline_stages', 'contacts_segments'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
        DB::statement('alter table contacts_contacts drop column if exists merged_into_id, drop column if exists merged_at');
    }
};
