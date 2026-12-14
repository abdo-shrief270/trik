<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Each person's language (#89): `ar` or `en`. The app shows itself in it and the emails sent to them use it.
 * Arabic is Trik's default, so existing people start in Arabic; sign-up takes the browser's language.
 * A constant default: adding the column rewrites nothing, whatever the table's size.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table users add column if not exists locale varchar(2) not null default 'ar' constraint users_locale_check check (locale in ('ar', 'en'))");
    }

    public function down(): void
    {
        DB::statement('alter table users drop column if exists locale');
    }
};
