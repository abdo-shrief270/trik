<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Team supervision (WP27: #277–#280), new shard tables only (the previous release never reads them):
 *  - team_coaching_notes: private notes from a supervisor to an agent (#277), optionally about a conversation.
 *  - team_quality_checklists, team_quality_reviews: what a good conversation looks like, and reviews of an agent's
 *    conversations against it with a score 0–100 (#278).
 *  - team_targets: a monthly target per agent (confirmed orders, delivered orders and value) and how commission is
 *    counted (#279).
 *  - team_activity_days: per agent and day, first and last seen and minutes active in the app (#280). Only from the
 *    app's heartbeat (once a minute while it is open): no keystrokes, no screen, no message content.
 * People (`agent_id`, `user_id`, `*_by`) are users.id in the catalog: no foreign key (ADR 0015).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table team_coaching_notes (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                agent_id uuid not null,
                author_id uuid not null,
                conversation_id uuid references inbox_conversations (id) on delete set null,
                body varchar(4000) not null,
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create index team_coaching_notes_agent_idx on team_coaching_notes (workspace_id, agent_id, created_at desc, id desc)');
        RowLevelSecurity::enable('team_coaching_notes');

        DB::statement(<<<'SQL'
            create table team_quality_checklists (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(80) not null,
                items jsonb not null,
                archived_at timestamptz,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('team_quality_checklists');

        DB::statement(<<<'SQL'
            create table team_quality_reviews (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                checklist_id uuid not null references team_quality_checklists (id) on delete restrict,
                agent_id uuid not null,
                conversation_id uuid references inbox_conversations (id) on delete set null,
                reviewer_id uuid not null,
                answers jsonb not null,
                score smallint not null check (score between 0 and 100),
                comment varchar(2000),
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create index team_quality_reviews_agent_idx on team_quality_reviews (workspace_id, agent_id, created_at desc, id desc)');
        DB::statement('create index team_quality_reviews_created_idx on team_quality_reviews (workspace_id, created_at desc, id desc)');
        RowLevelSecurity::enable('team_quality_reviews');

        DB::statement(<<<'SQL'
            create table team_targets (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                month date not null check (extract(day from month) = 1),
                confirmed_orders integer check (confirmed_orders >= 0),
                delivered_orders integer check (delivered_orders >= 0),
                delivered_value bigint check (delivered_value >= 0),
                commission_per_delivered bigint not null default 0 check (commission_per_delivered >= 0),
                commission_rate_bp integer not null default 0 check (commission_rate_bp between 0 and 10000),
                updated_by uuid,
                created_at timestamptz,
                updated_at timestamptz,
                unique (workspace_id, user_id, month)
            )
            SQL);
        RowLevelSecurity::enable('team_targets');

        DB::statement(<<<'SQL'
            create table team_activity_days (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                day date not null,
                first_seen_at timestamptz not null,
                last_seen_at timestamptz not null,
                active_minutes integer not null default 0,
                primary key (workspace_id, user_id, day)
            )
            SQL);
        DB::statement('create index team_activity_days_day_idx on team_activity_days (day)');
        RowLevelSecurity::enable('team_activity_days');
    }

    public function down(): void
    {
        foreach (['team_activity_days', 'team_targets', 'team_quality_reviews', 'team_quality_checklists', 'team_coaching_notes'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
