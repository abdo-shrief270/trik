<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Teams, assignment and response-time targets on conversations (#84, #58, #231):
 *  - team_id: the team (queue) the conversation belongs to; a deleted team leaves it without one.
 *  - assignment_source: who chose the assignee (`person` or `auto`); automatic reassignment leaves a person's choice
 *    alone unless the workspace says otherwise.
 *  - awaiting_since: the oldest customer message no person has answered yet (null once someone replies). Automatic
 *    messages (welcome, away, confirmations) don't stop the clock.
 *  - first_reply_at / last_reply_at: a person's first reply to this customer ever (the first-response target applies
 *    until then, the next-response target after), and the latest one.
 *  - response_due_at / response_breached_at: the target for the current wait (business-hours aware) and when it passed.
 *  - last_message_automatic: the last message was sent by Trik on its own (welcome, away); it doesn't mark the
 *    conversation read.
 * Nullable, or a constant default: adding them rewrites nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table inbox_conversations
                add column team_id uuid references team_teams (id) on delete set null,
                add column assignment_source varchar(6) check (assignment_source in ('person', 'auto')),
                add column awaiting_since timestamptz,
                add column first_reply_at timestamptz,
                add column last_reply_at timestamptz,
                add column response_due_at timestamptz,
                add column response_breached_at timestamptz,
                add column last_message_automatic boolean not null default false
            SQL);
        DB::statement('create index inbox_conversations_team_idx on inbox_conversations (workspace_id, team_id, status, last_message_at desc, id desc) where team_id is not null');
        DB::statement('create index inbox_conversations_team_fk_idx on inbox_conversations (team_id) where team_id is not null');
        // the breach sweep: waits with a due time not yet marked
        DB::statement('create index inbox_conversations_due_idx on inbox_conversations (response_due_at) where awaiting_since is not null and response_breached_at is null');
        // the "overdue" filter: only conversations someone still has to answer, in the list's order
        DB::statement('create index inbox_conversations_waiting_idx on inbox_conversations (workspace_id, last_message_at desc, id desc) where awaiting_since is not null and response_due_at is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists inbox_conversations_waiting_idx');
        DB::statement('drop index if exists inbox_conversations_due_idx');
        DB::statement('drop index if exists inbox_conversations_team_fk_idx');
        DB::statement('drop index if exists inbox_conversations_team_idx');
        DB::statement(<<<'SQL'
            alter table inbox_conversations
                drop column if exists team_id, drop column if exists assignment_source, drop column if exists awaiting_since,
                drop column if exists first_reply_at, drop column if exists last_reply_at, drop column if exists response_due_at,
                drop column if exists response_breached_at, drop column if exists last_message_automatic
            SQL);
    }
};
