<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When a code was handed to the SMS gateway (SendCodeBySms): written before the call, so a worker that is killed at the gateway
 * never sends the code a second time. Null: not yet, or the gateway surely didn't take it. The release before ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table developer_otp_codes add column if not exists sms_claimed_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('alter table developer_otp_codes drop column if exists sms_claimed_at');
    }
};
