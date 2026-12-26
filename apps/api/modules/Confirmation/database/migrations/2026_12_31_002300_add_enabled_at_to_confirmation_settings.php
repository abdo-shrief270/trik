<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Since when a shop's order confirmation is on, for "Order confirmation turned on, since 23 Dec" in Trik HQ. Null while it is
 * off, and for a shop that turned it on before this column (nothing is guessed). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table confirmation_settings add column if not exists enabled_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('alter table confirmation_settings drop column if exists enabled_at');
    }
};
