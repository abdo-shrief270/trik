<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Application\GulfSeed;

/**
 * Saudi and Emirati places (#296) in `addresses_districts`, next to Egypt's: reference data, a copy in every database
 * (trik:migrate runs this on each). The table already allows any country; only rows are added.
 */
return new class extends Migration
{
    public function up(): void
    {
        GulfSeed::sync(DB::connection());
    }

    public function down(): void
    {
        DB::table('addresses_districts')->whereIn('country', ['SA', 'AE'])->delete();
    }
};
