<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Whether an export holds phones and emails in clear, so only people who may see them download it. Null for the files of the
 * release before (it doesn't write the column): treated as clear.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table contacts_exports add column if not exists with_pii boolean');
    }

    public function down(): void
    {
        DB::statement('alter table contacts_exports drop column if exists with_pii');
    }
};
