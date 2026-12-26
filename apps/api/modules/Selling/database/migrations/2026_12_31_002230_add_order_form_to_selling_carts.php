<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The order form in a chat (#112): one form is one order. `form_id` is the form's own id (unique per workspace, the index is
 * in the next migration), and `deposit_asked_at` says that asking for its deposit was started, so a retry doesn't ask twice.
 * Nullable columns without a default: no rewrite, and v1.12.0 keeps working without them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table selling_carts add column if not exists form_id uuid, add column if not exists deposit_asked_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('alter table selling_carts drop column if exists form_id, drop column if exists deposit_asked_at');
    }
};
