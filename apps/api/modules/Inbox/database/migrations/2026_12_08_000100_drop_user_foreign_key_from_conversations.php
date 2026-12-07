<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Conversations live on the workspace's shard, users in the catalog (ADR 0015): a shard can't check a key into another
 * database. The column stays (the assignee's catalog id).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table inbox_conversations drop constraint if exists inbox_conversations_assignee_id_fkey');
    }

    public function down(): void
    {
        DB::statement('alter table inbox_conversations add constraint inbox_conversations_assignee_id_fkey foreign key (assignee_id) references users(id) on delete set null');
    }
};
