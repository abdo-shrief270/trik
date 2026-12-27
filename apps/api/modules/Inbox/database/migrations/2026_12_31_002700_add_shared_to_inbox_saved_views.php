<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A saved view can be shared with the workspace. A constant default: no rewrite. The release before ignores it and keeps showing
 * each person their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table inbox_saved_views add column if not exists shared boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table inbox_saved_views drop column if exists shared');
    }
};
