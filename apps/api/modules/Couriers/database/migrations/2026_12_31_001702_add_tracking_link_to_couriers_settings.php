<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Which page the shipping updates link to: the courier's own (as before) or Trik's /track/<token>. A constant default: no
 * rewrite of the table, and the release before keeps saving settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement("alter table couriers_settings add column if not exists tracking_link varchar(10) not null default 'courier' check (tracking_link in ('courier', 'trik'))");
    }

    public function down(): void
    {
        DB::statement('alter table couriers_settings drop column if exists tracking_link');
    }
};
