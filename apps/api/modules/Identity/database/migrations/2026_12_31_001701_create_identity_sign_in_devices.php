<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The devices an account signed in from (E12), to tell its owner about a new one. Only a hash of what identifies a device:
 * no address, no browser name. In the catalog, like `users`, and gone with the account. A new table: the release before
 * never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign key locks `users` briefly
        DB::statement(<<<'SQL'
            create table identity_sign_in_devices (
                user_id uuid not null references users (id) on delete cascade,
                device_hash char(64) not null,
                signed_in boolean not null default true,
                first_seen_at timestamptz not null,
                last_seen_at timestamptz not null,
                told_at timestamptz,
                primary key (user_id, device_hash)
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_sign_in_devices');
    }
};
