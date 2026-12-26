<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Small pictures of products (#112): Trik fetches the store's picture once, makes a thumbnail of it and keeps that here
 * (a few KB), because the app's pages load no picture from a shop's own site. `source_key` names what the thumbnail was
 * made of, so a new picture in the store replaces it; a picture that couldn't be read is `failed` until `retry_at`.
 * Goes with its product and its workspace. A new table: the release before never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock their tables briefly
        DB::statement(<<<'SQL'
            create table if not exists commerce_product_pictures (
                product_id uuid primary key references commerce_products (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                source_key char(64) not null,
                status varchar(10) not null check (status in ('ready', 'failed')),
                mime varchar(20),
                body bytea check (body is null or octet_length(body) <= 65536),
                reason varchar(40),
                retry_at timestamptz,
                fetched_at timestamptz not null default now(),
                check ((status = 'ready') = (body is not null))
            )
            SQL);
        DB::statement('create index if not exists commerce_product_pictures_workspace_idx on commerce_product_pictures (workspace_id)');
        RowLevelSecurity::enable('commerce_product_pictures');
    }

    public function down(): void
    {
        DB::statement('drop table if exists commerce_product_pictures');
    }
};
