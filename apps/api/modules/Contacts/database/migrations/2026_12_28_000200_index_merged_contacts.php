<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Merged contacts (#273): the rows merged into a contact (its other phones, the conversation history), and a
 * customer's possible duplicates by email. Built concurrently so the previous release keeps writing contacts; both
 * partial (merged rows are a handful per workspace; contacts without an email are left out).
 * A half-built index from an interrupted run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'contacts_contacts_merged_idx' => 'on contacts_contacts (merged_into_id) where merged_into_id is not null',
        // a customer's possible duplicates by email (#273)
        'contacts_contacts_email_idx' => 'on contacts_contacts (workspace_id, lower(email)) where email is not null',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            $invalid = DB::selectOne('select not i.indisvalid as invalid from pg_index i where i.indexrelid = to_regclass(?)', ['public.'.$name]);
            if ($invalid !== null && (bool) $invalid->invalid) {
                DB::statement('drop index concurrently if exists '.$name);
            }
            DB::statement("create index concurrently if not exists {$name} {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement('drop index concurrently if exists '.$name);
        }
    }
};
