<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The shard directory (ADR 0015): which shard holds each workspace's data. Every existing workspace is on shard 1,
 * the catalog's own database until a second shard is configured.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table workspaces add column if not exists shard smallint not null default 1 check (shard >= 1)');
        DB::statement('create index if not exists workspaces_shard_idx on workspaces (shard)');
    }

    public function down(): void
    {
        DB::statement('alter table workspaces drop column if exists shard');
    }
};
