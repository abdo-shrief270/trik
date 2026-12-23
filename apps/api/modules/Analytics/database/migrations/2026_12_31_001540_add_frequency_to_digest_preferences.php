<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Send it weekly instead" (ui-refresh A12): a member who turned the digest on chooses daily (the default) or weekly.
 * Weekly comes on Saturday (the week starts on Saturday in Egypt) with the seven days up to Friday. Additive: the
 * previous release reads `enabled` only and sends daily.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // never queue the live release behind a waiting lock
        DB::statement("alter table analytics_digest_preferences add column if not exists frequency varchar(8) not null default 'daily'");
        DB::statement('alter table analytics_digest_preferences drop constraint if exists analytics_digest_preferences_frequency_check');
        DB::statement("alter table analytics_digest_preferences add constraint analytics_digest_preferences_frequency_check check (frequency in ('daily', 'weekly'))");
    }

    public function down(): void
    {
        DB::statement('alter table analytics_digest_preferences drop constraint if exists analytics_digest_preferences_frequency_check');
        DB::statement('alter table analytics_digest_preferences drop column if exists frequency');
    }
};
