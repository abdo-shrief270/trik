<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When the customer pressed the last button that counted, by WhatsApp's clock: one pressed before it but delivered late
 * no longer undoes it (ConfirmationEngine::reply). Additive: null until the next answer, and the previous release ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table confirmation_runs add column if not exists answered_at timestamptz');
        });
    }

    public function down(): void
    {
        DB::statement('alter table confirmation_runs drop column if exists answered_at');
    }
};
