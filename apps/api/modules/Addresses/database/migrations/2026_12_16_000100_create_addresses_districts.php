<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Application\DistrictSeed;

/**
 * Local address data (#90): districts, cities and areas by governorate, from modules/Addresses/data/eg.php. Reference
 * data (no workspace, no row-level security), read-only for the app role: only migrations write it. A country column
 * so Gulf countries can join later. `search` holds every spelling, normalised, for the trigram search (pg_trgm).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create extension if not exists pg_trgm');
        DB::statement(<<<'SQL'
            create table addresses_districts (
                country char(2) not null,
                code varchar(64) not null,
                governorate varchar(8) not null,
                kind varchar(16) not null check (kind in ('district', 'city', 'markaz', 'new_city', 'area')),
                name_ar varchar(120) not null,
                name_en varchar(120) not null,
                aliases jsonb not null default '[]',
                search text not null,
                data_version varchar(16) not null,
                primary key (country, code)
            )
            SQL);
        DB::statement('create index addresses_districts_governorate on addresses_districts (country, governorate)');
        DB::statement('create index addresses_districts_search on addresses_districts using gin (search gin_trgm_ops)');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("revoke insert, update, delete, truncate on addresses_districts from \"{$role}\"");
        }

        DistrictSeed::sync(DB::connection());
    }

    public function down(): void
    {
        DB::statement('drop table if exists addresses_districts');
    }
};
