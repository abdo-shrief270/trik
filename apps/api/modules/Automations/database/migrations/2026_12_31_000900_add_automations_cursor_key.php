<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review follow-up: the "cart abandoned" trigger pages carts by (update time, id), so carts sharing an update time at a
 * page boundary are never skipped. `cursor_key` keeps the last cart's exact time and id (`cursor_at` keeps the time,
 * for the release before, which reads only it). Nullable, no default: a catalog-only change, instant.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table automations_automations add column if not exists cursor_key varchar(100)');
    }

    public function down(): void
    {
        DB::statement('alter table automations_automations drop column if exists cursor_key');
    }
};
