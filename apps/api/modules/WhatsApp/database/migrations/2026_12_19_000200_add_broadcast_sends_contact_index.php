<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A contact's campaign messages, newest first, for the contact timeline (#77). Created on the partitioned parent (each
 * partition gets its own); campaigns are not rolled out yet, so the partitions are small.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists whatsapp_broadcast_sends_contact_idx on whatsapp_broadcast_sends (workspace_id, contact_phone, created_at desc, id desc)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists whatsapp_broadcast_sends_contact_idx');
    }
};
