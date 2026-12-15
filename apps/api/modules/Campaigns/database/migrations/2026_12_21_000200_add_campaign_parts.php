<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Campaigns that continue tomorrow: a campaign bigger than what is left of the workspace's daily broadcast limit sends
 * what fits today (part 1) and the rest on the next day(s), one part a day, instead of being refused.
 *
 * - campaigns_campaigns.part: parts queued so far (0 before the start); `parts_estimated` the expected total;
 *   `remaining_count` recipients frozen at the start but not queued yet; `next_part_at` when the next part is due (the
 *   workspace's next midnight, or the end of quiet hours for marketing); `remaining_cancelled_at` when the seller
 *   cancelled the remaining parts; `deferred_for_daily_limit` a start moved to the next day because nothing was left today.
 * - campaigns_pending_recipients: the frozen audience still to send, in order (`ordinal`). A part takes the next rows,
 *   re-checks their consent, queues them and deletes them, in one transaction. Contact ids are the workspace's contacts
 *   (no foreign key: another module's table; a deleted contact is simply not allowed any more).
 * Adds columns with defaults and a new table: the previous release keeps working (it never reads them). Safe on a large
 * campaigns_campaigns (the inbox routing migration's pattern): constant defaults (no rewrite), the check added NOT VALID
 * and validated afterwards (no scan under the ACCESS EXCLUSIVE lock), the index built CONCURRENTLY. Not in a
 * transaction (concurrent builds can't run in one): every step is safe to run again, and an interrupted build's INVALID
 * index is dropped and built again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table campaigns_campaigns
                add column if not exists part integer not null default 0,
                add column if not exists parts_estimated integer,
                add column if not exists remaining_count integer not null default 0,
                add column if not exists next_part_at timestamptz,
                add column if not exists remaining_cancelled_at timestamptz,
                add column if not exists deferred_for_daily_limit boolean not null default false
            SQL);
        if (DB::selectOne("select 1 as found from pg_constraint where conname = 'campaigns_campaigns_remaining_count_check' and conrelid = 'campaigns_campaigns'::regclass") === null) {
            DB::statement('alter table campaigns_campaigns add constraint campaigns_campaigns_remaining_count_check check (remaining_count >= 0) not valid');
        }
        DB::statement('alter table campaigns_campaigns validate constraint campaigns_campaigns_remaining_count_check');

        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.campaigns_campaigns_next_part_idx']);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists campaigns_campaigns_next_part_idx');
        }
        DB::statement("create index concurrently if not exists campaigns_campaigns_next_part_idx on campaigns_campaigns (next_part_at) where status = 'sending' and next_part_at is not null");

        DB::statement(<<<'SQL'
            create table if not exists campaigns_pending_recipients (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                campaign_id uuid not null references campaigns_campaigns (id) on delete cascade,
                ordinal integer not null,
                contact_id uuid not null,
                phone varchar(20) not null,
                primary key (campaign_id, ordinal)
            )
            SQL);
        RowLevelSecurity::enable('campaigns_pending_recipients');
    }

    public function down(): void
    {
        DB::statement('drop table if exists campaigns_pending_recipients');
        DB::statement('drop index concurrently if exists campaigns_campaigns_next_part_idx');
        DB::statement('alter table campaigns_campaigns drop constraint if exists campaigns_campaigns_remaining_count_check');
        DB::statement('alter table campaigns_campaigns drop column if exists part, drop column if exists parts_estimated, drop column if exists remaining_count,'
            .' drop column if exists next_part_at, drop column if exists remaining_cancelled_at, drop column if exists deferred_for_daily_limit');
    }
};
