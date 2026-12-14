<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The consent ledger (#76): every grant and revocation of a contact's consent, per channel and purpose, with where it
 * came from, who made it and whether the seller attested an opt-in. Append-only: the app role can't update or delete
 * entries; the newest entry (ids are UUIDv7) is the contact's current state. Deleting the contact (or the workspace)
 * removes its entries.
 *
 * `actor_id` is the team member (users.id in the catalog): no foreign key, shard tables never reference the catalog
 * (ADR 0015). The index serves the current state of one contact and the audience scan (opted-in contacts in id order).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table contacts_consents (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                channel varchar(16) not null check (channel in ('whatsapp')),
                purpose varchar(16) not null check (purpose in ('marketing', 'utility')),
                status varchar(16) not null check (status in ('granted', 'revoked')),
                source varchar(16) not null check (source in ('manual', 'csv_import', 'stop_word', 'api')),
                attested boolean not null default false,
                actor_id uuid,
                created_at timestamptz not null default now(),
                check (status = 'revoked' or attested)
            )
            SQL);
        DB::statement('create index contacts_consents_current_idx on contacts_consents (workspace_id, channel, purpose, contact_id, id desc)');
        DB::statement('create index contacts_consents_contact_idx on contacts_consents (contact_id, id desc)');
        RowLevelSecurity::enable('contacts_consents');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement(sprintf('revoke update, delete on table contacts_consents from "%s"', $role));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts_consents');
    }
};
