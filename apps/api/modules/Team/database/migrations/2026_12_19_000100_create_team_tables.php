<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Teams, agents and the inbox's working rules (#84, #86, #59, #58, #132, #231). All on the workspace's shard, under
 * row-level security. User ids are the catalog's (no foreign key across databases, ADR 0015).
 *
 *  - team_settings: one row per workspace (defaults when absent): business hours and closures in the workspace's time
 *    zone, the assignment rule, auto-away, welcome and away messages (off by default), response-time targets.
 *  - team_teams / team_team_members: teams (departments) and who is in them; a team may override the assignment rule.
 *  - team_agents: each member's status (online, away, offline), capacity (open conversations), shift and round-robin
 *    position. A missing row is an offline agent with no limit who follows the workspace's hours.
 *  - team_auto_messages: welcome and away messages sent, once per inbound message (idempotency) and rate-limited per
 *    contact; pruned after 30 days.
 *  - team_assignment_events: the conversation's assignment timeline (who, by whom, why).
 *  - team_response_breaches: each wait that passed its response target (for reports), written by `team:tick`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table team_settings (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                hours_enabled boolean not null default false,
                hours jsonb not null default '{}',
                closures jsonb not null default '[]',
                assignment_strategy varchar(12) not null default 'off' check (assignment_strategy in ('off', 'round_robin', 'least_busy')),
                reassign_offline boolean not null default false,
                reassign_manual boolean not null default false,
                auto_away_minutes smallint default 10 check (auto_away_minutes between 1 and 240),
                welcome_enabled boolean not null default false,
                welcome_text jsonb not null default '{}',
                away_enabled boolean not null default false,
                away_text jsonb not null default '{}',
                auto_message_cooldown_hours smallint not null default 12 check (auto_message_cooldown_hours between 1 and 168),
                first_response_minutes integer check (first_response_minutes between 1 and 10080),
                next_response_minutes integer check (next_response_minutes between 1 and 10080),
                response_business_hours boolean not null default true,
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('team_settings');

        DB::statement(<<<'SQL'
            create table team_teams (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(80) not null,
                assignment_strategy varchar(12) check (assignment_strategy in ('off', 'round_robin', 'least_busy')),
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index team_teams_name_idx on team_teams (workspace_id, lower(name))');
        RowLevelSecurity::enable('team_teams');

        DB::statement(<<<'SQL'
            create table team_team_members (
                team_id uuid not null references team_teams (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                created_at timestamptz,
                primary key (team_id, user_id)
            )
            SQL);
        DB::statement('create index team_team_members_user_idx on team_team_members (workspace_id, user_id)');
        RowLevelSecurity::enable('team_team_members');

        DB::statement(<<<'SQL'
            create table team_agents (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                status varchar(8) not null default 'offline' check (status in ('online', 'away', 'offline')),
                status_source varchar(6) not null default 'manual' check (status_source in ('manual', 'auto')),
                status_changed_at timestamptz,
                last_seen_at timestamptz,
                capacity smallint check (capacity between 1 and 1000),
                shift jsonb,
                last_assigned_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz,
                primary key (workspace_id, user_id)
            )
            SQL);
        // the auto-away sweep: online agents by when they were last seen
        DB::statement("create index team_agents_seen_idx on team_agents (last_seen_at) where status <> 'offline'");
        RowLevelSecurity::enable('team_agents');

        DB::statement(<<<'SQL'
            create table team_auto_messages (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                kind varchar(8) not null check (kind in ('welcome', 'away')),
                inbound_message_id uuid not null,
                message_id uuid,
                created_at timestamptz not null,
                unique (workspace_id, inbound_message_id)
            )
            SQL);
        DB::statement('create index team_auto_messages_contact_idx on team_auto_messages (workspace_id, contact_id, kind, created_at desc)');
        DB::statement('create index team_auto_messages_created_idx on team_auto_messages (created_at)');
        RowLevelSecurity::enable('team_auto_messages');

        DB::statement(<<<'SQL'
            create table team_assignment_events (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                conversation_id uuid not null references inbox_conversations (id) on delete cascade,
                assignee_id uuid,
                previous_assignee_id uuid,
                team_id uuid,
                previous_team_id uuid,
                source varchar(8) not null check (source in ('person', 'auto')),
                reason varchar(16),
                actor_id uuid,
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create index team_assignment_events_conversation_idx on team_assignment_events (conversation_id, created_at desc, id desc)');
        RowLevelSecurity::enable('team_assignment_events');

        DB::statement(<<<'SQL'
            create table team_response_breaches (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                conversation_id uuid not null references inbox_conversations (id) on delete cascade,
                due_at timestamptz not null,
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create index team_response_breaches_created_idx on team_response_breaches (workspace_id, created_at)');
        RowLevelSecurity::enable('team_response_breaches');
    }

    public function down(): void
    {
        foreach (['team_response_breaches', 'team_assignment_events', 'team_auto_messages', 'team_agents', 'team_team_members', 'team_teams', 'team_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
