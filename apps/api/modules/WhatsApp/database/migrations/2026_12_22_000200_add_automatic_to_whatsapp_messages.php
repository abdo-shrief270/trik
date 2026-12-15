<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `automatic` on each message (#553): sent by Trik on its own (the welcome and away messages, SendMessage(automatic:
 * true)), so the thread can show it, not only the conversation's last message. A constant default on the partitioned
 * table: catalog-only on every partition (no rewrite, no scan), and the previous release's inserts get `false`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table whatsapp_messages add column if not exists automatic boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table whatsapp_messages drop column if exists automatic');
    }
};
