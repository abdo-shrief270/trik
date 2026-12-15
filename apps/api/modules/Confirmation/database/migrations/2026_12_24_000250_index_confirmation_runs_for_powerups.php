<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The ladder's two lookups on confirmation_runs (#194), built concurrently so the release before keeps writing runs:
 *  - a customer's text finds the runs waiting on their phone (stop on reply), one query per webhook batch;
 *  - a failed message finds the run it was the last message of (131026, "not on WhatsApp").
 * A half-built index from an interrupted run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'confirmation_runs_phone_idx' => "(workspace_id, customer_phone) where status = 'sent'",
        'confirmation_runs_message_idx' => '(last_message_id) where last_message_id is not null',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement('drop index concurrently if exists '.$name);
            }
            DB::statement("create index concurrently if not exists {$name} on confirmation_runs {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement('drop index concurrently if exists '.$name);
        }
    }
};
