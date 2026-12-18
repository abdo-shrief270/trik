<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * #66: the Meta commerce catalogue linked to a number (product cards are sent from it). A nullable column without a
 * default: a catalogue change only, no rewrite of the table. The previous release ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table whatsapp_numbers add column if not exists catalog_id varchar(64)');
    }

    public function down(): void
    {
        DB::statement('alter table whatsapp_numbers drop column if exists catalog_id');
    }
};
