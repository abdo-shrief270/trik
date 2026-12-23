<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The desk's saved replies (ui-refresh H8, H9): texts staff reuse when answering sellers. Registry table, like the
 * tickets: Trik's own text, never tenant data. And a ticket event for a support access link put on the ticket
 * (`access`: staff only, like a note).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // never queue the live release behind a waiting lock
        DB::statement(<<<'SQL'
            create table support_saved_replies (
                id uuid primary key,
                title varchar(80) not null,
                body varchar(5000) not null,
                language varchar(2) check (language in ('ar', 'en')),
                created_by uuid references users (id) on delete set null,
                updated_by uuid references users (id) on delete set null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create unique index support_saved_replies_title on support_saved_replies (lower(title))');

        DB::statement('alter table support_ticket_events drop constraint if exists support_ticket_events_kind_check');
        DB::statement("alter table support_ticket_events add constraint support_ticket_events_kind_check check (kind in ('message', 'note', 'status', 'assignment', 'priority', 'access'))");
    }

    public function down(): void
    {
        DB::statement("delete from support_ticket_events where kind = 'access'");
        DB::statement('alter table support_ticket_events drop constraint if exists support_ticket_events_kind_check');
        DB::statement("alter table support_ticket_events add constraint support_ticket_events_kind_check check (kind in ('message', 'note', 'status', 'assignment', 'priority'))");
        DB::statement('drop table if exists support_saved_replies');
    }
};
