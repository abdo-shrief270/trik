<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The workspace's queue of open delivery rescues (W9, `GET /v1/couriers/rescues`), newest first: a partial index on the
 * open statuses only (finished rescues are most rows and are never listed by default). Additive; the table is small.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // behind a long write it fails instead of queueing everyone behind it: run it again
        DB::statement("create index if not exists couriers_rescues_queue on couriers_rescues (workspace_id, id desc) where status in ('scheduled', 'sent', 'awaiting_address', 'needs_agent')");
        DB::statement('create index if not exists couriers_rescues_workspace on couriers_rescues (workspace_id, id desc)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists couriers_rescues_queue');
        DB::statement('drop index if exists couriers_rescues_workspace');
    }
};
