<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Application\CountryRuleBackfill;

/**
 * Unpaid, unlocked subscriptions follow the country rule (owner decision 2026-12-21): #591's backfill pinned them to the
 * currency they were billed in then (source `previous`). On the database being migrated, in batches of 500, each
 * workspace in its own short transaction under its row lock, audited (`billing.currency_changed`, `country_rule`);
 * locked or paid subscriptions are untouched (CountryRuleBackfill). Changes data only, on columns the previous release
 * (v1.7.0) doesn't have a use for: safe while it serves. Safe to repeat
 * (`php artisan billing:currency-follow-country` re-runs it on every shard). A workspace that fails is reported and
 * left as it was; the migration fails so the run is noticed, and running it again continues.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // the work runs inside each workspace, which routes the default connection to its shard: put the migration's back
        $connection = DB::getDefaultConnection();
        try {
            $result = app(CountryRuleBackfill::class)->run($connection);
        } finally {
            DB::setDefaultConnection($connection);
        }
        if ($result['failed'] > 0) {
            throw new RuntimeException("Billing currency: {$result['failed']} subscription(s) could not be moved to the country rule (see the error log); run the migration again.");
        }
    }

    public function down(): void
    {
        // data only: a moved subscription follows its country, as a new one does (nothing to undo)
    }
};
