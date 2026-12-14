<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Address capture is off until the seller turns it on (decided 2026-12-14; the low-confidence line stays 60).
 * No release shipped it on: create_confirmation_address_requests now adds the column with `default false`, so a
 * database getting it with v1.6.0 starts every workspace off. A database that already ran that migration (development,
 * CI, a lab) gets the new default here for workspaces saved from now on; rows already stored keep their value: no row
 * is rewritten.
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
