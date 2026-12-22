<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review follow-ups of WP26 (#586). The foreign keys without an index: a customer's deletion or merge (`on delete set
 * null`, ChannelsMergeStep, an erasure) would scan channels_identities (suggested_contact_id) and channels_handoffs
 * (contact_id); a chat link's deletion would scan channels_handoffs (chat_link_id). Partial where the column is mostly
 * null. Also the people of a workspace by their last message, for the inbox search by name (Identities::search).
 * Built concurrently, outside a transaction, while the release before keeps writing; a half-built index from an
 * interrupted run is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const array INDEXES = [
        'channels_identities_suggested_idx' => 'channels_identities (suggested_contact_id) where suggested_contact_id is not null',
        'channels_handoffs_contact_idx' => 'channels_handoffs (contact_id) where contact_id is not null',
        'channels_handoffs_chat_link_idx' => 'channels_handoffs (chat_link_id)',
        'channels_identities_recent_idx' => 'channels_identities (workspace_id, last_inbound_at desc nulls last, id desc)',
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
