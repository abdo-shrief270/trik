<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Shopify's expiring offline tokens: the refresh token (encrypted by the model), when both end, and which of Trik's
 * Shopify apps the token came from. Nullable columns only, no default: no rewrite, and the previous release ignores them.
 * A store connected before has none of them and keeps its token as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            alter table commerce_stores
                add column if not exists app_client_id varchar(64),
                add column if not exists refresh_token text,
                add column if not exists token_expires_at timestamptz,
                add column if not exists refresh_expires_at timestamptz
        SQL);
    }

    public function down(): void
    {
        DB::statement('alter table commerce_stores drop column if exists app_client_id, drop column if exists refresh_token, drop column if exists token_expires_at, drop column if exists refresh_expires_at');
    }
};
