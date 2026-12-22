<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The customer's "Add to cart" taps already applied (#587 follow-up): one row per inbound WhatsApp message, written in
 * the same transaction as the cart change, so the job that answers the tap can be retried (its reply failed) without
 * adding the item twice. Ids only, no personal data; rows older than a week are deleted as new taps come
 * (ShopperReplies). New table on the workspace's shard: the previous release never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists selling_shopper_taps (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                message_id varchar(64) not null,
                action varchar(10) not null,
                created_at timestamptz not null default now(),
                primary key (workspace_id, message_id)
            )
            SQL);
        DB::statement('create index if not exists selling_shopper_taps_age_idx on selling_shopper_taps (workspace_id, created_at)');
        RowLevelSecurity::enable('selling_shopper_taps');
    }

    public function down(): void
    {
        DB::statement('drop table if exists selling_shopper_taps');
    }
};
