<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The broadcast daily cap (#424) counts a workspace's sends since midnight UTC on every broadcast. Created on the
 * partitioned parent, like the table's other indexes: Postgres builds it on every partition and on new ones.
 *
 * A plain CREATE INDEX on the parent locks every partition while it builds: fine today because the table is empty.
 * Once it holds data, build the NEXT index on this table with CREATE INDEX ... ON ONLY the parent, then CREATE INDEX
 * CONCURRENTLY on each partition, then ALTER INDEX ... ATTACH PARTITION for each.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists whatsapp_broadcast_sends_workspace_day_idx on whatsapp_broadcast_sends (workspace_id, created_at)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists whatsapp_broadcast_sends_workspace_day_idx');
    }
};
