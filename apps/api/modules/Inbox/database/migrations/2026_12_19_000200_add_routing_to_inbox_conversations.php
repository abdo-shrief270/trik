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
 *
 * Without blocking the webhook path on a large table: the columns are nullable or have a constant default (no
 * rewrite); the foreign key and the check are added NOT VALID (no scan under the ACCESS EXCLUSIVE lock) and validated
 * afterwards (SHARE UPDATE EXCLUSIVE: writes go on); the indexes are built CONCURRENTLY. Not in a transaction
 * (concurrent builds can't run in one): every step is safe to run again, and an interrupted build's INVALID index is
 * dropped and built again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<string, string> */
    private const array INDEXES = [
        'inbox_conversations_team_idx' => '(workspace_id, team_id, status, last_message_at desc, id desc) where team_id is not null',
        'inbox_conversations_team_fk_idx' => '(team_id) where team_id is not null',
        // the breach sweep: waits with a due time not yet marked
        'inbox_conversations_due_idx' => '(response_due_at) where awaiting_since is not null and response_breached_at is null',
        // the "overdue" filter: only conversations someone still has to answer, in the list's order
        'inbox_conversations_waiting_idx' => '(workspace_id, last_message_at desc, id desc) where awaiting_since is not null and response_due_at is not null',
    ];

    /** @var array<string, string> */
    private const array CONSTRAINTS = [
        'inbox_conversations_team_id_fkey' => 'foreign key (team_id) references team_teams (id) on delete set null',
        'inbox_conversations_assignment_source_check' => "check (assignment_source in ('person', 'auto'))",
    ];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table inbox_conversations
                add column if not exists team_id uuid,
                add column if not exists assignment_source varchar(6),
                add column if not exists awaiting_since timestamptz,
                add column if not exists first_reply_at timestamptz,
                add column if not exists last_reply_at timestamptz,
                add column if not exists response_due_at timestamptz,
                add column if not exists response_breached_at timestamptz,
                add column if not exists last_message_automatic boolean not null default false
            SQL);

        foreach (self::CONSTRAINTS as $name => $definition) {
            if (DB::selectOne("select 1 as found from pg_constraint where conname = ? and conrelid = 'inbox_conversations'::regclass", [$name]) === null) {
                DB::statement("alter table inbox_conversations add constraint {$name} {$definition} not valid");
            }
            DB::statement("alter table inbox_conversations validate constraint {$name}");
        }

        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement("drop index concurrently if exists {$name}");
            }
            DB::statement("create index concurrently if not exists {$name} on inbox_conversations {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::INDEXES)) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
        DB::statement(<<<'SQL'
            alter table inbox_conversations
                drop column if exists team_id, drop column if exists assignment_source, drop column if exists awaiting_since,
                drop column if exists first_reply_at, drop column if exists last_reply_at, drop column if exists response_due_at,
                drop column if exists response_breached_at, drop column if exists last_message_automatic
            SQL);
    }
};
