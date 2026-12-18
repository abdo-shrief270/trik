<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Results per ad (#224): the ad touches and the ad-attributed orders of a period, without scanning the other touches.
 * Partial indexes (ad rows only), small; additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create index if not exists channels_touches_ad_idx on channels_touches (workspace_id, at) where kind = 'ad'");
        DB::statement("create index if not exists channels_attributions_ad_idx on channels_attributions (workspace_id, placed_at) where kind = 'ad'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists channels_touches_ad_idx');
        DB::statement('drop index if exists channels_attributions_ad_idx');
    }
};
