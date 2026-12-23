<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The order a saved view lists conversations in (W1). A constant default: no rewrite, and the release before ignores it. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement("alter table inbox_saved_views add column if not exists sort varchar(20) not null default 'newest' check (sort in ('newest', 'oldest_waiting'))");
    }

    public function down(): void
    {
        DB::statement('alter table inbox_saved_views drop column if exists sort');
    }
};
