<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Changing your own email (S1): the new address waits here until the link sent to it is used. Only the SHA-256 of the
 * link's token is kept; the link works for an hour. Nullable columns without defaults (no rewrite); the partial unique
 * index covers only the few rows with a change in progress, so building it is instant. The previous release ignores
 * the columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        // the wait for the table's lock is capped: behind a long transaction this fails (run it again) instead of queueing every query
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table users add column if not exists pending_email varchar(255)');
        DB::statement('alter table users add column if not exists pending_email_token char(64)');
        DB::statement('alter table users add column if not exists pending_email_expires_at timestamptz(0)');
        DB::statement('create unique index if not exists users_pending_email_token_unique on users (pending_email_token) where pending_email_token is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists users_pending_email_token_unique');
        DB::statement('alter table users drop column if exists pending_email_expires_at');
        DB::statement('alter table users drop column if exists pending_email_token');
        DB::statement('alter table users drop column if exists pending_email');
    }
};
