<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Results per ad (#224): the ad touches and the ad-attributed orders of a period, without scanning the other touches.
 * Partial indexes (ad rows only). channels_touches and channels_attributions grow with every conversation and order,
 * so they are built concurrently, outside a transaction, while the release before keeps writing. A half-built index
 * from an interrupted run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'channels_touches_ad_idx' => "channels_touches (workspace_id, at) where kind = 'ad'",
        'channels_attributions_ad_idx' => "channels_attributions (workspace_id, placed_at) where kind = 'ad'",
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement('drop index concurrently if exists '.$name);
            }
            DB::statement("create index concurrently if not exists {$name} on {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement('drop index concurrently if exists '.$name);
        }
    }
};
