<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Local formats (#92): each workspace's time zone and currency, for dates, amounts and the messages Trik sends its
 * customers. Constant defaults: adding them rewrites nothing. Shard copies of `workspaces` get them through ShardMirror.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table workspaces add column if not exists timezone varchar(64) not null default 'Africa/Cairo', add column if not exists currency char(3) not null default 'EGP'");
    }

    public function down(): void
    {
        DB::statement('alter table workspaces drop column if exists currency, drop column if exists timezone');
    }
};
