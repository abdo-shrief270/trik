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
 * Safe while the previous release serves, without blocking the webhook path on a large table: the new columns are
 * nullable or have a constant default (no rewrite), dropping NOT NULL changes no row, and the foreign key and the check
 * are added NOT VALID (no scan under the ACCESS EXCLUSIVE lock) and validated afterwards in their own statements
 * (SHARE UPDATE EXCLUSIVE: reads and writes go on). Not in a transaction, so that lock isn't held through the
 * validation: every step is safe to run again. The previous release never writes a non-WhatsApp row (the flags are
 * off), and every row it writes passes the check. The unique index on identity_id is built concurrently by the next
 * migration.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** @var array<string, string> */
    private const array CONSTRAINTS = [
        'inbox_conversations_identity_id_fkey' => 'foreign key (identity_id) references channels_identities (id) on delete cascade',
        'inbox_conversations_channel_check' => <<<'SQL'
            check (
                (channel = 'whatsapp' and contact_id is not null and identity_id is null)
                or (channel in ('messenger', 'instagram', 'webchat') and identity_id is not null and contact_id is null)
            )
            SQL,
    ];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table inbox_conversations
                add column if not exists channel varchar(10) not null default 'whatsapp',
                add column if not exists identity_id uuid,
                alter column contact_id drop not null
            SQL);

        foreach (self::CONSTRAINTS as $name => $definition) {
            if (DB::selectOne("select 1 as found from pg_constraint where conname = ? and conrelid = 'inbox_conversations'::regclass", [$name]) === null) {
                DB::statement("alter table inbox_conversations add constraint {$name} {$definition} not valid");
            }
            DB::statement("alter table inbox_conversations validate constraint {$name}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::CONSTRAINTS) as $name) {
            DB::statement("alter table inbox_conversations drop constraint if exists {$name}");
        }
        DB::statement("delete from inbox_conversations where channel <> 'whatsapp'");
        DB::statement('alter table inbox_conversations alter column contact_id set not null');
        DB::statement('alter table inbox_conversations drop column if exists identity_id, drop column if exists channel');
    }
};
