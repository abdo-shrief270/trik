<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Direct privacy requests (#293): a customer asks the seller for their data or to be forgotten, and the seller records
 * it in Trik. New nullable columns on compliance_requests (a small table; nothing rewritten, the previous release
 * ignores them):
 *  - requested_by: the member who recorded it (users.id in the catalog: no foreign key from a shard table);
 *  - verification: how the requester was verified (method, reference), encrypted at rest;
 *  - due_at: the answer's deadline (the SLA, `compliance.sla_days`, 30 by default);
 *  - subject_hash: a keyed hash of the phone, so a second open request for the same person is found without storing
 *    the phone in clear.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table compliance_requests add column if not exists requested_by uuid');
        DB::statement('alter table compliance_requests add column if not exists verification text');
        DB::statement('alter table compliance_requests add column if not exists due_at timestamptz');
        DB::statement('alter table compliance_requests add column if not exists subject_hash varchar(64)');
        DB::statement("create index if not exists compliance_requests_open_subject_idx on compliance_requests (workspace_id, subject_hash) where status <> 'done' and subject_hash is not null");
        DB::statement("create index if not exists compliance_requests_due_idx on compliance_requests (due_at) where status <> 'done' and due_at is not null");
    }

    public function down(): void
    {
        DB::statement('drop index if exists compliance_requests_due_idx');
        DB::statement('drop index if exists compliance_requests_open_subject_idx');
        foreach (['subject_hash', 'due_at', 'verification', 'requested_by'] as $column) {
            DB::statement("alter table compliance_requests drop column if exists {$column}");
        }
    }
};
