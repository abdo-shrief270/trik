<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Billing polish (#147, owner 2026-12-22): `billing_usage.gate` may also be `unsent`, an order the confirmation engine
 * didn't send for confirmation (written with cap or block only). The overage decision counts it whenever it entered, so
 * the cap is exact (UsageMeter::recordAndCountBefore).
 *
 * Safe while the previous release serves: v1.7.0 has no `gate` at all; the pre-polish v1.8 code never writes `unsent`,
 * bills every order but `blocked` (an `unsent` one is billed, as it should be) and its decision doesn't count an `unsent`
 * order (only `allowed` and undecided ones), so after a rollback confirmations can go past the cap (billing still stops at it). Not in one
 * transaction: the check is swapped in a short one (ACCESS EXCLUSIVE, metadata only, its wait capped by lock_timeout) and
 * comes back NOT VALID, then is validated in its own statement (reads and writes go on). Every step is safe to repeat.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->swap("gate is null or gate in ('allowed', 'blocked', 'unsent')");
    }

    public function down(): void
    {
        DB::statement("update billing_usage set gate = null where gate = 'unsent'");
        $this->swap("gate is null or gate in ('allowed', 'blocked')");
    }

    private function swap(string $check): void
    {
        DB::transaction(function () use ($check): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table billing_usage drop constraint if exists billing_usage_gate_check');
            DB::statement("alter table billing_usage add constraint billing_usage_gate_check check ({$check}) not valid");
        });
        DB::statement('alter table billing_usage validate constraint billing_usage_gate_check');
    }
};
