<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What's new (ui-refresh A11): release notes for sellers, written by Trik staff in HQ, shown in the help menu with an
 * unread count. Registry tables (no row-level security), like platform_announcements: the same for every workspace.
 *
 *  - platform_whats_new: an entry in Arabic and English (kind new, improved or fixed; the release it came with; an
 *    optional path in the app), visible from `published_at` until withdrawn.
 *  - platform_whats_new_reads: per user, when they last opened the feed; entries published after it are unread.
 *
 * And the audit log's "needed step-up" filter (ui-refresh H19): events recorded on a route behind `platform.step-up`
 * carry `request.step_up = true`; a partial index keeps that filter cheap.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // never queue the live release behind a waiting lock
        DB::statement(<<<'SQL'
            create table platform_whats_new (
                id uuid primary key,
                kind varchar(16) not null check (kind in ('new', 'improved', 'fixed')),
                version varchar(20),
                title_ar varchar(120) not null,
                title_en varchar(120) not null,
                body_ar varchar(500) not null,
                body_en varchar(500) not null,
                link varchar(200),
                published_at timestamptz not null,
                withdrawn_at timestamptz,
                created_by varchar(255) not null,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index platform_whats_new_published on platform_whats_new (published_at desc) where withdrawn_at is null');

        DB::statement(<<<'SQL'
            create table platform_whats_new_reads (
                user_id uuid primary key references users (id) on delete cascade,
                seen_at timestamptz not null
            )
            SQL);

        DB::statement("create index if not exists platform_audit_events_step_up_idx on platform_audit_events (at desc) where (request->>'step_up') = 'true'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists platform_audit_events_step_up_idx');
        DB::statement('drop table if exists platform_whats_new_reads');
        DB::statement('drop table if exists platform_whats_new');
    }
};
