<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One conversation per Messenger, Instagram or website chat person (WP26): the unique key RecordChannelActivity's
 * upsert uses. Partial (only those rows, so it stays small), but inbox_conversations is large, so it is built
 * concurrently, outside a transaction, while the release before keeps writing. A half-built index from an interrupted
 * run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string NAME = 'inbox_conversations_identity_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::NAME]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::NAME);
        }
        DB::statement('create unique index concurrently if not exists '.self::NAME.' on inbox_conversations (workspace_id, identity_id) where identity_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::NAME);
    }
};
