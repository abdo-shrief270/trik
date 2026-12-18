<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Do not message" tombstones (owner decision 2026-12-18): erasing a customer (#293) deletes their contact and its
 * consent ledger, proof of an opt-out included. Before that, each opt-out they had (the newest consent entry per channel
 * and purpose is a revocation) leaves a row here: the workspace and the number sealed with the tombstone key
 * (`TombstoneToken`; before TOMBSTONE_KEY, an HMAC under a secret derived from the app key), the channel, the purpose,
 * where the opt-out came from and the day. No readable personal data. A contact created again for that number (an import, a new chat, the
 * API) gets the opt-out back, so campaigns, automations and back-in-stock alerts (which all read the ledger) skip it.
 *
 * Never purged by retention; removed only with the workspace (on delete cascade). Append-only for the app role, like the
 * ledger. The primary key serves the lookup by hash. Additive: the previous release never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists contacts_optout_tombstones (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                phone_hash char(64) not null check (phone_hash ~ '^[0-9a-f]{64}$'),
                channel varchar(16) not null check (channel in ('whatsapp')),
                purpose varchar(16) not null check (purpose in ('marketing', 'utility')),
                source varchar(16) not null check (source in ('manual', 'csv_import', 'stop_word', 'api')),
                opted_out_on date not null,
                created_at timestamptz not null default now(),
                primary key (workspace_id, phone_hash, channel, purpose)
            )
            SQL);
        RowLevelSecurity::enable('contacts_optout_tombstones');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement(sprintf('revoke update, delete, truncate on table contacts_optout_tombstones from "%s"', $role));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts_optout_tombstones');
    }
};
