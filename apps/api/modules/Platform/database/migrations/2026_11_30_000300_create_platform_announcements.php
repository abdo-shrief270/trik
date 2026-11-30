<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Announcements and maintenance mode (#434, ADR 0013 §8). Registry tables (no row-level security): platform
 * configuration set by staff.
 *
 *  - platform_announcements: a banner in the app, in Arabic and English, for everyone or some workspaces
 *    (`workspace_ids`, null = everyone), shown between `starts_at` and `ends_at`. Ending one sets `ends_at`.
 *  - platform_maintenance: one row. While `enabled`, app writes answer 503 `maintenance` with the message
 *    (App\Support\Maintenance\Maintenance); admin routes, sign-in and webhooks keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_announcements (
                id uuid primary key,
                tone varchar(16) not null check (tone in ('info', 'warning', 'incident')),
                body_ar varchar(500) not null,
                body_en varchar(500) not null,
                workspace_ids jsonb,
                starts_at timestamptz not null,
                ends_at timestamptz,
                created_by varchar(255) not null,
                created_at timestamptz not null default now(),
                ended_by varchar(255),
                check (ends_at is null or ends_at > starts_at)
            )
            SQL);
        DB::statement('create index platform_announcements_window on platform_announcements (starts_at, ends_at)');

        DB::statement(<<<'SQL'
            create table platform_maintenance (
                id smallint primary key default 1 check (id = 1),
                enabled boolean not null default false,
                message_ar varchar(500),
                message_en varchar(500),
                changed_by varchar(255),
                changed_at timestamptz
            )
            SQL);
        DB::statement('insert into platform_maintenance (id, enabled) values (1, false)');
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_maintenance');
        DB::statement('drop table if exists platform_announcements');
    }
};
