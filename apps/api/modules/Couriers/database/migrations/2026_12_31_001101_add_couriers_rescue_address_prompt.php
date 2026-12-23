<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Delivery rescue (#196, code review): the message that asked the customer for the corrected address, so a reply that
 * quotes it (or the rescue's own message) goes to that rescue when the customer has two waiting. Additive, nullable:
 * the previous release ignores it. The wait for the table's lock is capped
 * (lock_timeout).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table couriers_rescues add column if not exists address_prompt_id uuid');
    }

    public function down(): void
    {
        DB::statement('alter table couriers_rescues drop column if exists address_prompt_id');
    }
};
