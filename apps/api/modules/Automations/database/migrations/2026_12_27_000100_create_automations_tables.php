<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Automations (WP21: #245, #131, #130, #240): rules, flows and journeys of a workspace, all on the workspace's shard.
 *
 *  - automations_automations  what the team edits: a name, the draft definition (jsonb, validated by
 *                             Domain\Definition), the status (draft → active ⇄ paused, archived) and the published version.
 *  - automations_versions     every published definition, frozen (#252: rollback publishes an older one again). A run
 *                             follows the version it started on, whatever is published later.
 *  - automations_runs         one customer going through one automation. `trigger_key` makes an entry idempotent (the
 *                             same order event or customer message never starts the same automation twice); at most one
 *                             live run per automation and customer (partial unique index). Waits are `next_at`, found by
 *                             the minute tick through a partial index (ids only, on every shard).
 *  - automations_run_steps    every step a run took, with its outcome, its skip or failure code and its estimated cost;
 *                             unique per run and step, so a retried job never repeats a step (a send, a webhook).
 *
 * New tables only: nothing for the previous release to trip on. `created_by`, `published_by` are team members (users.id
 * in the catalog): no foreign key, shard tables never reference the catalog (ADR 0015).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table automations_automations (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(120) not null,
                description varchar(500),
                status varchar(10) not null default 'draft' check (status in ('draft', 'active', 'paused', 'archived')),
                trigger_type varchar(32),
                priority smallint not null default 100 check (priority between 0 and 1000),
                draft jsonb not null,
                draft_updated_at timestamptz,
                published_version_id uuid,
                published_version integer,
                recipe_key varchar(64),
                cursor_at timestamptz,
                last_error jsonb,
                created_by uuid,
                updated_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                check (status = 'draft' or status = 'archived' or published_version_id is not null)
            )
            SQL);
        DB::statement('create index automations_automations_workspace_idx on automations_automations (workspace_id, id desc)');
        DB::statement("create index automations_automations_active_idx on automations_automations (workspace_id, trigger_type) where status = 'active'");
        RowLevelSecurity::enable('automations_automations');

        DB::statement(<<<'SQL'
            create table automations_versions (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                automation_id uuid not null references automations_automations (id) on delete cascade,
                version integer not null,
                trigger_type varchar(32) not null,
                definition jsonb not null,
                publisher_pii boolean not null default false,
                published_by uuid,
                created_at timestamptz not null default now(),
                unique (automation_id, version)
            )
            SQL);
        RowLevelSecurity::enable('automations_versions');

        DB::statement(<<<'SQL'
            create table automations_runs (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                automation_id uuid not null references automations_automations (id) on delete cascade,
                version_id uuid not null references automations_versions (id) on delete cascade,
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                trigger_type varchar(32) not null,
                trigger_key varchar(200) not null,
                status varchar(10) not null default 'running' check (status in ('running', 'waiting', 'completed', 'exited', 'failed')),
                current_step varchar(32),
                next_at timestamptz,
                context jsonb not null default '{}'::jsonb,
                exit_reason varchar(32),
                error jsonb,
                steps_taken smallint not null default 0,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                finished_at timestamptz,
                unique (automation_id, trigger_key),
                check (status <> 'waiting' or next_at is not null)
            )
            SQL);
        DB::statement("create unique index automations_runs_live_idx on automations_runs (automation_id, contact_id) where status in ('running', 'waiting')");
        DB::statement("create index automations_runs_due_idx on automations_runs (next_at) where status = 'waiting'");
        DB::statement("create index automations_runs_stuck_idx on automations_runs (updated_at) where status = 'running'");
        DB::statement('create index automations_runs_contact_idx on automations_runs (workspace_id, contact_id, created_at desc)');
        DB::statement('create index automations_runs_history_idx on automations_runs (workspace_id, automation_id, id desc)');
        RowLevelSecurity::enable('automations_runs');

        DB::statement(<<<'SQL'
            create table automations_run_steps (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                run_id uuid not null references automations_runs (id) on delete cascade,
                automation_id uuid not null references automations_automations (id) on delete cascade,
                step_id varchar(32) not null,
                step_type varchar(16) not null,
                status varchar(10) not null check (status in ('pending', 'waiting', 'done', 'skipped', 'failed')),
                code varchar(48),
                outcome jsonb,
                cost_micros bigint,
                message_id uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (run_id, step_id)
            )
            SQL);
        DB::statement('create index automations_run_steps_stats_idx on automations_run_steps (automation_id, step_id, status)');
        RowLevelSecurity::enable('automations_run_steps');
    }

    public function down(): void
    {
        Schema::dropIfExists('automations_run_steps');
        Schema::dropIfExists('automations_runs');
        Schema::dropIfExists('automations_versions');
        Schema::dropIfExists('automations_automations');
    }
};
