<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The overage setting changed during a period (#147): `billing_subscriptions.overage_carry` keeps, for that period, how
 * many orders were counted and how many extra orders were billable when it last changed
 * (`{"period_start": <unix>, "used": n, "billed": n}`). Lowering the setting before the period closes then can't drop
 * extra orders already let through, and raising it can't bill orders that were held back. Nullable, no default: a
 * metadata-only change the previous release ignores.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table billing_subscriptions add column if not exists overage_carry jsonb');
    }

    public function down(): void
    {
        DB::statement('alter table billing_subscriptions drop column if exists overage_carry');
    }
};
