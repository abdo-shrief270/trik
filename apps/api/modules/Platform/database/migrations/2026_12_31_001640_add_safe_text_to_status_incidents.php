<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "What is safe" on a status incident (C11: "Nothing is lost: delayed messages are sent in order"), in Arabic and
 * English, both or neither. Nullable without a default: no rewrite, and the release before leaves it empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // never queue the live release behind a waiting lock
        DB::statement('alter table platform_status_incidents add column if not exists safe_ar varchar(500), add column if not exists safe_en varchar(500)');
    }

    public function down(): void
    {
        DB::statement('alter table platform_status_incidents drop column if exists safe_ar, drop column if exists safe_en');
    }
};
