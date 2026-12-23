<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When the account-wide sign-in limit locked an account (20 failures an hour, LoginRequest), until when: so Trik HQ can
 * list locked accounts (ui-refresh H6) and staff can unlock one with a reason (H7). The limiter in Redis stays the
 * source of truth for signing in; this column only mirrors it (written when the lock starts, cleared on unlock).
 * Additive: the previous release ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // never queue the live release behind a waiting lock
        DB::statement('alter table users add column if not exists sign_in_locked_until timestamptz');
        DB::statement('create index if not exists users_sign_in_locked_idx on users (sign_in_locked_until) where sign_in_locked_until is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists users_sign_in_locked_idx');
        DB::statement('alter table users drop column if exists sign_in_locked_until');
    }
};
