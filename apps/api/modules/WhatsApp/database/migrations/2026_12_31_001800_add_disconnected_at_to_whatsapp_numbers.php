<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** When a number was disconnected, for "Your WhatsApp number was disconnected at 10:42" on the store's own page. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table whatsapp_numbers add column if not exists disconnected_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('alter table whatsapp_numbers drop column if exists disconnected_at');
    }
};
