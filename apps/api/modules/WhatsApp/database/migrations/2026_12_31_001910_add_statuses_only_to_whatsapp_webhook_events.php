<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Whether a stored delivery holds nothing but statuses (DeliveryKind): those are applied in any order, beside the
 * customers' messages, which keep theirs. Nullable without a default, so no partition is rewritten; null (a row of the
 * release before) is applied in order. Additive: the previous release ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'"); // never queue the live intake behind a waiting lock
            DB::statement('alter table whatsapp_webhook_events add column if not exists statuses_only boolean');
        });
    }

    public function down(): void
    {
        DB::statement('alter table whatsapp_webhook_events drop column if exists statuses_only');
    }
};
