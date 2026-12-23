<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Booking a shipment calls the courier outside the database transaction (code review): the shipment row is claimed first
 * (`booking`), committed, the courier is called, and the answer is recorded in a second transaction (`booked`, or
 * `failed` with the problem code). `booking_key` is sent with the booking and kept across retries on the same courier
 * account, so a retry after a timeout or a crash can't book the parcel twice.
 *
 * Additive and safe while the previous release serves: existing rows (and rows the previous release writes) get the
 * default `booked`; the previous release never sees a `booking` row except during the deploy itself. couriers_shipments
 * is small (the courier connectors are behind the `couriers` flag): the check constraint's scan is cheap. The wait for the
 * ACCESS EXCLUSIVE lock is capped (lock_timeout): behind a long transaction the migration fails instead of queueing every
 * reader behind it; run it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            alter table couriers_shipments
                add column if not exists booking_state varchar(16) not null default 'booked' check (booking_state in ('booking', 'booked', 'failed')),
                add column if not exists booking_key uuid,
                add column if not exists booking_started_at timestamptz,
                add column if not exists booking_error varchar(64)
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            alter table couriers_shipments
                drop column if exists booking_state,
                drop column if exists booking_key,
                drop column if exists booking_started_at,
                drop column if exists booking_error
            SQL);
    }
};
