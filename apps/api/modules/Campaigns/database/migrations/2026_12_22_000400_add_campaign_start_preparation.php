<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A start in steps (#554): a campaign bigger than what is left of today's broadcast limit writes its frozen audience
 * to campaigns_pending_recipients a chunk per transaction first (`prepare_state`: the purpose, the audience cursor and
 * how many are written; null when no preparation is under way), then queues today's part in one short transaction.
 * `skipped_count`: recipients frozen at the start but left out of a later part (opted out, blocked or deleted since).
 *
 * A nullable column and a constant default: no table rewrite; the previous release never reads them (a start it runs
 * meanwhile writes the audience in one transaction, as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table campaigns_campaigns add column if not exists prepare_state jsonb, add column if not exists skipped_count integer not null default 0');
    }

    public function down(): void
    {
        DB::statement('alter table campaigns_campaigns drop column if exists prepare_state, drop column if exists skipped_count');
    }
};
