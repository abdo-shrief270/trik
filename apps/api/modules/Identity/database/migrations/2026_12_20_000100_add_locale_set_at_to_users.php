<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When the person's language was set (#89, decided 2026-12-14): sign-up and a choice in the app set it. Until then
 * (every existing person: no backfill) the next sign-in or session load takes the browser's language once
 * (Identity\Application\BrowserLocale). A nullable column without a default: adding it rewrites nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table users add column if not exists locale_set_at timestamptz(0)');
    }

    public function down(): void
    {
        DB::statement('alter table users drop column if exists locale_set_at');
    }
};
