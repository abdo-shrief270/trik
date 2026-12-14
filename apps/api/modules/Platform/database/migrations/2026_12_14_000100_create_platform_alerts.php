<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Operational alerts (docs/architecture/notes/2026-12-failed-jobs-alert.md): one row per signal `platform:watch`
 * keeps (`failed_jobs.rate`, `failed_jobs.total`). The state, since when, when staff were last told, and the last
 * reading (counts, queue and job class names only). A registry table on the catalog, like platform_schedule_runs:
 * no workspace, no row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists platform_alerts (
                key varchar(100) primary key,
                state varchar(10) not null default 'ok' check (state in ('ok', 'warn', 'alert')),
                since timestamptz not null,
                notified_at timestamptz,
                last_reading jsonb not null default '{}',
                checked_at timestamptz not null,
                updated_at timestamptz not null
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists platform_alerts');
    }
};
