<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Snoozed conversations don't count as unread in the badges until they wake (decided 2026-12-14): the counter
 * triggers count a conversation as unread only while it is not snoozed (`snoozed_until is null`). Snoozing,
 * waking (WakeSnoozed, or the customer writing) and closing are ordinary updates, so the update trigger moves the
 * counters both ways. `assigned` is unchanged (a snoozed conversation is still yours).
 *
 * Counters already hold the conversations snoozed today: they are taken out in the same transaction, with the table
 * locked against conversation writes for that moment (the partial snooze index: only snoozed rows are read). Safe while
 * the previous release still serves: reads go on, writes wait for the short correction, and a write waiting behind the
 * lock runs the new functions once it commits. The wait for the lock is capped (lock_timeout): behind a long write the
 * migration fails and rolls back whole instead of holding up the webhook path; run it again. A run that finds the
 * functions already replaced does nothing (a re-run after the transaction committed but before the migration was
 * recorded doesn't subtract twice). BadgeCounts::recount (the nightly safety net) follows the same rule.
 */
return new class extends Migration
{
    private const string RULE = 'snoozed_until is null';

    public function up(): void
    {
        if ($this->applied()) {
            return;
        }
        $this->triggers("(status = 'open' and unread_count > 0 and snoozed_until is null)");
        $this->correct('-');
    }

    public function down(): void
    {
        if (! $this->applied()) {
            return;
        }
        $this->triggers("(status = 'open' and unread_count > 0)");
        $this->correct('+');
    }

    /** Whether the counter functions already leave snoozed conversations out (read inside this migration's transaction). */
    private function applied(): bool
    {
        // the primary, never a read replica: it must see this transaction's own (uncommitted) function
        $row = DB::selectOne("select prosrc from pg_proc where proname = 'inbox_badges_on_update' and pronamespace = 'public'::regnamespace", [], false);

        return $row !== null && str_contains((string) $row->prosrc, self::RULE);
    }

    /** The three counter functions (as created in create_inbox_badge_counts) with $unread as the unread rule. */
    private function triggers(string $unread): void
    {
        $contrib = fn (string $rows, string $sign): string => <<<SQL
            select workspace_id, '00000000-0000-0000-0000-000000000000'::uuid as user_id,
                   {$sign}{$unread}::int as d_unread, 0 as d_assigned
            from {$rows}
            union all
            select workspace_id, assignee_id, {$sign}{$unread}::int, {$sign}(status = 'open')::int
            from {$rows} where assignee_id is not null
            SQL;

        // the delete trigger skips workspaces being deleted (fix_inbox_badges_on_workspace_delete)
        $apply = fn (string $deltas, bool $onDelete = false): string => '
            insert into inbox_badge_counts as b (workspace_id, user_id, unread, assigned)
            select workspace_id, user_id, sum(d_unread), sum(d_assigned)
            from ('.$deltas.') as d
            '.($onDelete ? 'where exists (select 1 from workspaces w where w.id = d.workspace_id)' : '').'
            group by workspace_id, user_id
            having sum(d_unread) <> 0 or sum(d_assigned) <> 0
            order by workspace_id, user_id
            on conflict (workspace_id, user_id) do update
                set unread = b.unread + excluded.unread, assigned = b.assigned + excluded.assigned;';

        $bodies = [
            'insert' => $apply($contrib('new_rows', '+')),
            'update' => $apply($contrib('new_rows', '+')."\nunion all\n".$contrib('old_rows', '-')),
            'delete' => $apply($contrib('old_rows', '-'), onDelete: true),
        ];

        foreach ($bodies as $op => $body) {
            DB::statement(<<<SQL
                create or replace function inbox_badges_on_{$op}() returns trigger language plpgsql
                set search_path = pg_catalog, public as \$\$
                begin
                    {$body}
                    return null;
                end
                \$\$
                SQL);
        }
    }

    /** Takes the conversations snoozed now out of the unread counters ($sign '-'), or puts them back ('+'). */
    private function correct(string $sign): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('lock table inbox_conversations in share mode');
        DB::statement(<<<SQL
            insert into inbox_badge_counts as b (workspace_id, user_id, unread, assigned)
            select workspace_id, user_id, {$sign}count(*), 0
            from (
                select workspace_id, '00000000-0000-0000-0000-000000000000'::uuid as user_id from inbox_conversations
                where snoozed_until is not null and status = 'open' and unread_count > 0
                union all
                select workspace_id, assignee_id from inbox_conversations
                where snoozed_until is not null and status = 'open' and unread_count > 0 and assignee_id is not null
            ) as s
            group by workspace_id, user_id
            order by workspace_id, user_id
            on conflict (workspace_id, user_id) do update set unread = b.unread + excluded.unread
            SQL);
    }
};
