<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Conversations carry a channel (WP26). WhatsApp stays one conversation per customer (contact_id, the unique key the
 * webhook drain's upsert uses, unchanged). Instagram, Messenger and the website chat have one conversation per person
 * on an account (identity_id): those people have no phone, so no contact until someone on the team links one, and
 * their conversation keeps contact_id null (the linked customer is read through the identity).
 *
 * Safe while the previous release serves: the new column has a constant default (no table rewrite), dropping NOT
 * NULL changes no row, and the check is added NOT VALID then validated (no long exclusive lock). The previous release
 * never writes a non-WhatsApp row (the flags are off), and every row it writes passes the check.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table inbox_conversations add column if not exists channel varchar(10) not null default 'whatsapp'");
        DB::statement('alter table inbox_conversations add column if not exists identity_id uuid references channels_identities (id) on delete cascade');
        DB::statement('alter table inbox_conversations alter column contact_id drop not null');
        DB::statement('alter table inbox_conversations drop constraint if exists inbox_conversations_channel_check');
        DB::statement(<<<'SQL'
            alter table inbox_conversations add constraint inbox_conversations_channel_check check (
                (channel = 'whatsapp' and contact_id is not null and identity_id is null)
                or (channel in ('messenger', 'instagram', 'webchat') and identity_id is not null and contact_id is null)
            ) not valid
            SQL);
        DB::statement('alter table inbox_conversations validate constraint inbox_conversations_channel_check');
        DB::statement('create unique index if not exists inbox_conversations_identity_idx on inbox_conversations (workspace_id, identity_id) where identity_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists inbox_conversations_identity_idx');
        DB::statement('alter table inbox_conversations drop constraint if exists inbox_conversations_channel_check');
        DB::statement("delete from inbox_conversations where channel <> 'whatsapp'");
        DB::statement('alter table inbox_conversations alter column contact_id set not null');
        DB::statement('alter table inbox_conversations drop column if exists identity_id');
        DB::statement('alter table inbox_conversations drop column if exists channel');
    }
};
