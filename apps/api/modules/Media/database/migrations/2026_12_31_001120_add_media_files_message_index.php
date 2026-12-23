<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Privacy erasures and exports find a customer's files through their messages (MediaPersonalData: the messages of a
 * phone, then the files attached to them): an index on media_files.message_id, partial (uploads not sent yet and deposit
 * proofs have none). Built concurrently, outside a transaction, while the release before keeps writing (it never reads
 * the index); a half-built index from an interrupted run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const string NAME = 'media_files_message_idx';

    public function up(): void
    {
        $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.self::NAME]);
        if ($invalid !== null && (bool) $invalid->invalid) {
            DB::statement('drop index concurrently if exists '.self::NAME);
        }
        DB::statement('create index concurrently if not exists '.self::NAME.' on media_files (message_id) where message_id is not null');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists '.self::NAME);
    }
};
