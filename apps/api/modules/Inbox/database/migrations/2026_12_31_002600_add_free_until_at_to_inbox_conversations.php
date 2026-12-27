<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When the message was sent whose status said `free_until` (null: Trik's own first guess, 72 hours). So an older status that arrives late never
 * changes it. No default and no index: nothing is rewritten, and the release before ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table inbox_conversations add column if not exists free_until_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('alter table inbox_conversations drop column if exists free_until_at');
    }
};
