<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The audit log by target (#515): HQ's target filter and a user's security changes. Partial (only rows with a target),
 * created on the partitioned parent, so Postgres builds it on every partition and on each new one. Additive only: the
 * previous release keeps working. The table holds staff activity (thousands of rows a month), so the short lock of a
 * plain build is fine (CONCURRENTLY isn't allowed on a partitioned parent).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists platform_audit_events_target_idx on platform_audit_events (target_id, at desc) where target_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists platform_audit_events_target_idx');
    }
};
