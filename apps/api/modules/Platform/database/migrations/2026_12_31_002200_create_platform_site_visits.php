<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Which link brought people to the marketing site (#177): totals per Cairo day and source, and nothing else. No address,
 * device, time of day or id of a visitor has a column here. A registry table like platform_announcements (no workspace,
 * no row-level security), on the catalog.
 *
 * `source` is the link's name ("reel1" of trik.chat/?r=reel1); '' is a visit without one; '*' is every name past the
 * day's cap (SiteVisits::SOURCES_A_DAY).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // never queue the live release behind a waiting lock
        DB::statement(<<<'SQL'
            create table platform_site_visits (
                day date not null,
                source varchar(40) not null check (source in ('', '*') or source ~ '^[a-z]([a-z0-9_-]*[a-z0-9])?$'),
                visits bigint not null default 0,
                pages bigint not null default 0,
                whatsapp bigint not null default 0,
                primary key (day, source)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_site_visits');
    }
};
