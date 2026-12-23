<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `api_key_id` on each message: the developer API key that sent it (POST /v1/public/messages and one-time codes), so a
 * workspace's message costs can be split per key. Nullable, no default, no foreign key (the key lives in the Developer
 * module and may be revoked and pruned; the id stays as history): catalog-only on every partition, no rewrite, no
 * scan. The previous release's inserts leave it null. The ACCESS EXCLUSIVE wait is capped by lock_timeout: behind a long
 * write the migration fails instead of queueing every reader behind it (run it again).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table whatsapp_messages add column if not exists api_key_id uuid');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table whatsapp_messages drop column if exists api_key_id');
        });
    }
};
