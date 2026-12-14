<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The contacts list (#91): newest first, and a phone search that matches the start of the stored digits. The unique
 * (workspace_id, phone) index follows the database's collation, which can't serve `like '2010%'`; varchar_pattern_ops
 * can (equality too).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists contacts_contacts_list_idx on contacts_contacts (workspace_id, created_at desc, id desc)');
        DB::statement('create index if not exists contacts_contacts_phone_prefix_idx on contacts_contacts (workspace_id, phone varchar_pattern_ops)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists contacts_contacts_list_idx');
        DB::statement('drop index if exists contacts_contacts_phone_prefix_idx');
    }
};
