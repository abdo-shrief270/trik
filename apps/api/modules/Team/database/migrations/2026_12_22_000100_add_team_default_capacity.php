<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A workspace default capacity (#553): open conversations an agent without their own capacity may have (null = no
 * limit, as before). A nullable column on team_settings (one small row per workspace): the previous release never reads
 * it, and adding it rewrites nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table team_settings add column if not exists default_capacity smallint');
        DB::statement('alter table team_settings drop constraint if exists team_settings_default_capacity_check');
        DB::statement('alter table team_settings add constraint team_settings_default_capacity_check check (default_capacity between 1 and 1000)');
    }

    public function down(): void
    {
        DB::statement('alter table team_settings drop column if exists default_capacity');
    }
};
