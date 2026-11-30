<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The public status page's data (#440, ADR 0014 §5). Registry tables (no row-level security): staff write them in
 * Trik HQ; `GET /v1/status` publishes them.
 *
 *  - platform_status_incidents: an incident (investigating → identified → monitoring → resolved) or planned
 *    maintenance (scheduled → in_progress → completed), with its title in Arabic and English, its impact and the
 *    components it affects.
 *  - platform_status_updates: its timeline, each update in Arabic and English.
 *  - status_signals(): what the component states are computed from, across every real workspace (lab workspaces
 *    excluded): WhatsApp intake backlog, outgoing failures and stuck sends, store intake backlog. Counts and ages only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table platform_status_incidents (
                id uuid primary key,
                kind varchar(16) not null check (kind in ('incident', 'maintenance')),
                status varchar(16) not null check (status in ('investigating', 'identified', 'monitoring', 'resolved', 'scheduled', 'in_progress', 'completed')),
                impact varchar(16) not null check (impact in ('none', 'minor', 'major', 'critical')),
                components jsonb not null default '[]',
                title_ar varchar(200) not null,
                title_en varchar(200) not null,
                scheduled_start timestamptz,
                scheduled_end timestamptz,
                started_at timestamptz not null,
                resolved_at timestamptz,
                created_by varchar(255) not null,
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index platform_status_incidents_recent on platform_status_incidents (started_at desc)');
        DB::statement(<<<'SQL'
            create table platform_status_updates (
                id uuid primary key,
                incident_id uuid not null references platform_status_incidents (id) on delete cascade,
                status varchar(16) not null,
                body_ar varchar(2000) not null,
                body_en varchar(2000) not null,
                created_by varchar(255) not null,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index platform_status_updates_incident on platform_status_updates (incident_id, created_at)');

        DB::statement(<<<'SQL'
            create or replace function status_signals()
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
                with real_ws as (select id from workspaces where not sandbox)
                select jsonb_build_object(
                    'whatsapp_backlog_seconds', coalesce((
                        select extract(epoch from now() - min(e.created_at))::int from whatsapp_webhook_events e
                        where e.processed_at is null and e.attempts < 5 and e.workspace_id in (select id from real_ws)), 0),
                    'whatsapp_parked_1h', (
                        select count(*) from whatsapp_webhook_events e
                        where e.processed_at is null and e.attempts >= 5 and e.created_at > now() - interval '1 hour'
                          and e.workspace_id in (select id from real_ws)),
                    'sends_15m', (
                        select count(*) from whatsapp_messages m
                        where m.direction = 'out' and m.created_at > now() - interval '15 minutes' and m.workspace_id in (select id from real_ws)),
                    'sends_failed_15m', (
                        select count(*) from whatsapp_messages m
                        where m.direction = 'out' and m.status = 'failed' and m.created_at > now() - interval '15 minutes'
                          and m.workspace_id in (select id from real_ws)),
                    'sends_stuck', (
                        select count(*) from whatsapp_messages m
                        where m.direction = 'out' and m.status = 'queued' and m.created_at between now() - interval '1 day' and now() - interval '5 minutes'
                          and m.workspace_id in (select id from real_ws)),
                    'store_backlog_seconds', coalesce((
                        select extract(epoch from now() - min(e.created_at))::int from commerce_webhook_events e
                        where e.processed_at is null and e.attempts < 5 and e.workspace_id in (select id from real_ws)), 0),
                    'store_parked_1h', (
                        select count(*) from commerce_webhook_events e
                        where e.processed_at is null and e.attempts >= 5 and e.created_at > now() - interval '1 hour'
                          and e.workspace_id in (select id from real_ws))
                )
            $$
            SQL);
        DB::statement('revoke all on function status_signals() from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function status_signals() to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists status_signals()');
        DB::statement('drop table if exists platform_status_updates');
        DB::statement('drop table if exists platform_status_incidents');
    }
};
