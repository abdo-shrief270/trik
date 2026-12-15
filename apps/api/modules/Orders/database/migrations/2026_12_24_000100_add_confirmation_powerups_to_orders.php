<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Confirmation power-ups on the order itself, so the board and the order page read them without another module:
 *  - a hold (#190 risk actions, #198 duplicates): the order can't be confirmed until a person releases it;
 *  - the deposit it needs (#191, #192): what is due, what was paid, and its state (the details live in Payments);
 *  - what the duplicate and fake checks found (#198), and the risk action it got (#190).
 * Nullable columns only: the previous release keeps reading and writing orders as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table orders_orders
                add column if not exists held_at timestamptz,
                add column if not exists hold_reason varchar(32),
                add column if not exists deposit_status varchar(16) check (deposit_status in ('requested', 'paid', 'waived')),
                add column if not exists deposit_due integer check (deposit_due >= 0),
                add column if not exists deposit_paid integer check (deposit_paid >= 0),
                add column if not exists checks jsonb,
                add column if not exists risk_action varchar(16) check (risk_action in ('deposit', 'call', 'hold'))
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table orders_orders drop column if exists risk_action, drop column if exists checks, drop column if exists deposit_paid,'
            .' drop column if exists deposit_due, drop column if exists deposit_status, drop column if exists hold_reason, drop column if exists held_at');
    }
};
