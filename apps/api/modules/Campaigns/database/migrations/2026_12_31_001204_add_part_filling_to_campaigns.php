<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `part_filling` (#554 review): a day's part bigger than `campaigns.start.queue_chunk` is queued a chunk per
 * transaction (the workspace's broadcast lock is held for one chunk, not the whole part); while true, the current part
 * still has recipients to queue today and `next_part_at` is now, so a crash resumes it (the tick's continue job).
 *
 * A constant default: catalog-only, no rewrite. The previous release never reads it (it would queue the rest of the
 * day's part as a new part: the numbering only).
 */
return new class extends Migration
{
    public function up(): void
    {
        // behind a long campaign start this fails (run it again) instead of queueing every reader behind the ALTER
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table campaigns_campaigns add column if not exists part_filling boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table campaigns_campaigns drop column if exists part_filling');
    }
};
