<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Address capture is off until the seller turns it on (decided 2026-12-14; the low-confidence line stays 60).
 * v1.6.0 shipped create_confirmation_address_requests with the column `default true`; from here a workspace saved for
 * the first time starts off. Settings rows already stored keep their value (no row is rewritten): a seller who had it
 * on, by default or by choice, sees no change, the least surprising outcome. A metadata-only change (no table rewrite,
 * a brief ACCESS EXCLUSIVE lock); safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table confirmation_settings alter column address_capture set default false');
    }

    public function down(): void
    {
        DB::statement('alter table confirmation_settings alter column address_capture set default true');
    }
};
