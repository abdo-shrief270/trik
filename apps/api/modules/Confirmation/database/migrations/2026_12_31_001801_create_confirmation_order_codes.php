<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The code a shopper's "Confirm on WhatsApp" message carries (the shop's thank-you page): it ties the message to one
 * order of one store, by the store's own order id (the order itself may reach Trik a moment later). Short-lived, used once.
 * No personal data: the order id, and a hash of the exact message Trik wrote.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign key locks workspaces for a moment
        DB::statement(<<<'SQL'
            create table confirmation_order_codes (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                code char(10) not null,
                source varchar(20) not null,
                external_id varchar(100) not null,
                number_id uuid not null,
                text_hash char(64) not null,
                expires_at timestamptz not null,
                used_at timestamptz,
                created_at timestamptz not null default now(),
                unique (workspace_id, code)
            )
            SQL);
        DB::statement('create index confirmation_order_codes_order_idx on confirmation_order_codes (workspace_id, source, external_id)');
        DB::statement('create index confirmation_order_codes_expiry_idx on confirmation_order_codes (expires_at)');
        RowLevelSecurity::enable('confirmation_order_codes');
    }

    public function down(): void
    {
        Schema::dropIfExists('confirmation_order_codes');
    }
};
