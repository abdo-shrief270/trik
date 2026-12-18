<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The AI budget's hard stop under concurrency (WP22 review). Each model call in flight holds its worst-case cost here
 * (taken under a per-workspace advisory lock, released when the call is metered), so calls running at once see each
 * other: the month's spend plus the holds is what the budget is compared with. A hold left by a crashed worker expires
 * on its own. New table only; plus an index for the retention purge of voice note transcripts.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table ai_budget_holds (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                micros bigint not null check (micros >= 0),
                expires_at timestamptz not null
            )
            SQL);
        DB::statement('create index ai_budget_holds_ws_expires on ai_budget_holds (workspace_id, expires_at)');
        RowLevelSecurity::enable('ai_budget_holds');

        DB::statement('create index ai_transcripts_ws_created on ai_transcripts (workspace_id, created_at)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists ai_transcripts_ws_created');
        DB::statement('drop table if exists ai_budget_holds');
    }
};
