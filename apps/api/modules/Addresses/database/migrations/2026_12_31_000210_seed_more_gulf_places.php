<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Application\GulfSeed;

/**
 * Kuwait's, Qatar's, Bahrain's and Oman's places (#296) in `addresses_districts`, next to Egypt's, Saudi Arabia's and
 * the UAE's: reference data, a copy in every database (trik:migrate runs this on each). Rows only (an upsert by country
 * and code); the previous release ignores countries it doesn't know.
 */
return new class extends Migration
{
    public function up(): void
    {
        GulfSeed::sync(DB::connection());
    }

    public function down(): void
    {
        DB::table('addresses_districts')->whereIn('country', ['KW', 'QA', 'BH', 'OM'])->delete();
    }
};
