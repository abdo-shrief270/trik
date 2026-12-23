<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The inbox sorted by who has waited longest (W1, `sort=oldest_waiting`): only the conversations a customer waits in.
 *
 * Built CONCURRENTLY (the release before keeps writing), so not in a transaction; an interrupted build leaves an INVALID
 * index, dropped and built again on the next run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'inbox_conversations_oldest_waiting_idx' => '(workspace_id, awaiting_since, id) where awaiting_since is not null',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement("drop index concurrently if exists {$name}");
            }
            DB::statement("create index concurrently if not exists {$name} on inbox_conversations {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
    }
};
