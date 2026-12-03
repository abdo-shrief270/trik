<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The help desk (plan 2 in docs/plan/hq, phase D1): sellers' requests to Trik support, and the conversation about each.
 *
 * Registry tables, like platform_*: a ticket is a seller's correspondence with Trik, keyed by the seller's user, not
 * tenant data. Sellers read only their own tickets (`requester_id`), never internal notes; staff read them behind
 * `platform.desk.*`. `workspace_id` says which workspace it's about (set null when that workspace is deleted).
 *
 *  - support_tickets: subject, status (new → open → waiting → solved → closed), priority, reason tag, assignee, the
 *    channel it came from, the diagnostic context the app sent (never customer data), and the first-reply clock.
 *  - support_ticket_events: append-only: messages (seller or staff), internal notes, status and assignment changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table support_tickets (
                id uuid primary key,
                number bigint generated always as identity unique,
                requester_id uuid not null references users (id) on delete cascade,
                workspace_id uuid references workspaces (id) on delete set null,
                channel varchar(16) not null check (channel in ('app', 'whatsapp', 'email')),
                subject varchar(200) not null,
                status varchar(16) not null default 'new' check (status in ('new', 'open', 'waiting', 'solved', 'closed')),
                priority varchar(16) not null default 'normal' check (priority in ('low', 'normal', 'high', 'urgent')),
                reason varchar(40),
                assignee_id uuid references users (id) on delete set null,
                context jsonb not null default '{}',
                first_response_at timestamptz,
                last_seller_at timestamptz,
                solved_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index support_tickets_queue on support_tickets (status, updated_at desc)');
        DB::statement('create index support_tickets_requester on support_tickets (requester_id, updated_at desc)');
        DB::statement('create index support_tickets_assignee on support_tickets (assignee_id, status)');

        DB::statement(<<<'SQL'
            create table support_ticket_events (
                id uuid primary key,
                ticket_id uuid not null references support_tickets (id) on delete cascade,
                kind varchar(16) not null check (kind in ('message', 'note', 'status', 'assignment', 'priority')),
                author_type varchar(8) not null check (author_type in ('seller', 'staff', 'system')),
                author_id uuid references users (id) on delete set null,
                body text,
                data jsonb not null default '{}',
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index support_ticket_events_ticket on support_ticket_events (ticket_id, created_at)');
    }

    public function down(): void
    {
        DB::statement('drop table if exists support_ticket_events');
        DB::statement('drop table if exists support_tickets');
    }
};
