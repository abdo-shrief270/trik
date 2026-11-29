<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a workspace that has conversations failed: the cascade deletes its conversations, and the badge trigger
 * then tried to subtract them from inbox_badge_counts for a workspace that no longer exists (its counts are being
 * deleted by the same cascade). Found by the System Lab when deleting a lab environment after a load run.
 *
 * The delete trigger now skips workspaces that are gone. Deleting conversations normally is unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function inbox_badges_on_delete() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
                insert into inbox_badge_counts as b (workspace_id, user_id, unread, assigned)
                select workspace_id, user_id, sum(d_unread), sum(d_assigned)
                from (
                    select workspace_id, '00000000-0000-0000-0000-000000000000'::uuid as user_id,
                           -(status = 'open' and unread_count > 0)::int as d_unread, 0 as d_assigned
                    from old_rows
                    union all
                    select workspace_id, assignee_id, -(status = 'open' and unread_count > 0)::int, -(status = 'open')::int
                    from old_rows where assignee_id is not null
                ) as d
                -- a workspace being deleted takes its counts with it (cascade): nothing to adjust
                where exists (select 1 from workspaces w where w.id = d.workspace_id)
                group by workspace_id, user_id
                having sum(d_unread) <> 0 or sum(d_assigned) <> 0
                order by workspace_id, user_id
                on conflict (workspace_id, user_id) do update
                    set unread = b.unread + excluded.unread, assigned = b.assigned + excluded.assigned;
                return null;
            end
            $$
            SQL);
    }

    public function down(): void
    {
        // the previous body, without the filter
        DB::statement(<<<'SQL'
            create or replace function inbox_badges_on_delete() returns trigger language plpgsql
            set search_path = pg_catalog, public as $$
            begin
                insert into inbox_badge_counts as b (workspace_id, user_id, unread, assigned)
                select workspace_id, user_id, sum(d_unread), sum(d_assigned)
                from (
                    select workspace_id, '00000000-0000-0000-0000-000000000000'::uuid as user_id,
                           -(status = 'open' and unread_count > 0)::int as d_unread, 0 as d_assigned
                    from old_rows
                    union all
                    select workspace_id, assignee_id, -(status = 'open' and unread_count > 0)::int, -(status = 'open')::int
                    from old_rows where assignee_id is not null
                ) as d
                group by workspace_id, user_id
                having sum(d_unread) <> 0 or sum(d_assigned) <> 0
                order by workspace_id, user_id
                on conflict (workspace_id, user_id) do update
                    set unread = b.unread + excluded.unread, assigned = b.assigned + excluded.assigned;
                return null;
            end
            $$
            SQL);
    }
};
