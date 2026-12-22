<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Facebook commenters and their Messenger identity (review of #592). A Page's `feed` webhook names a commenter by an id
 * that is not the Page-scoped id (PSID) Messenger uses, so the block and opt-out check on automatic comment answers
 * found the linked customer only on Instagram (where both are the same Instagram-scoped id). Meta's answer to a private
 * reply names its recipient's PSID: one row per account and commenter id remembers it, so the commenter's later
 * comments find the Messenger person (and the customer the team linked them to). Ids only, no names or text; deleted
 * with the account, and with the person on a customer's erasure. New table on the workspace's shard: the previous
 * release never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists channels_commenter_links (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid not null references channels_accounts (id) on delete cascade,
                commenter_id varchar(128) not null,
                recipient_id varchar(128) not null,
                comment_id varchar(100),
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                primary key (account_id, commenter_id)
            )
            SQL);
        DB::statement('create index if not exists channels_commenter_links_recipient_idx on channels_commenter_links (account_id, recipient_id)');
        DB::statement('create index if not exists channels_commenter_links_workspace_idx on channels_commenter_links (workspace_id)');
        RowLevelSecurity::enable('channels_commenter_links');
    }

    public function down(): void
    {
        DB::statement('drop table if exists channels_commenter_links');
    }
};
