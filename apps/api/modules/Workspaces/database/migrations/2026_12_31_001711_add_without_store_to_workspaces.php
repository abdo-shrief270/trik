<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "I don't have a store" (setup): the shop sells in chats and adds its orders itself, so the setup's store step counts as
 * done. A constant default: adding it rewrites nothing. Shard copies of `workspaces` get it through ShardMirror.
 */
return new class extends Migration
{
    public function up(): void
    {
        // behind a long transaction on the table this fails (run it again) instead of queueing every reader
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table workspaces add column if not exists without_store boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table workspaces drop column if exists without_store');
    }
};
