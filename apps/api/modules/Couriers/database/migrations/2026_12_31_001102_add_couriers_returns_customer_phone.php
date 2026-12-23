<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Privacy requests reach returns (code review of #197): the customer's phone on each return, as on rescues, so a request
 * that names a phone finds that customer's return photos and notes even after the order itself was anonymised. Additive
 * and nullable (the previous release inserts without it; CouriersPersonalData fills those from the order when it runs);
 * existing rows are filled from their order (couriers_returns is small: returns are behind the `couriers` flag).
 * The wait for the table's lock is capped (lock_timeout).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement('alter table couriers_returns add column if not exists customer_phone varchar(32)');
        DB::statement(<<<'SQL'
            update couriers_returns r set customer_phone = o.customer_phone
            from orders_orders o
            where o.id = r.order_id and r.customer_phone is null and o.customer_phone <> ''
            SQL);
        DB::statement('create index if not exists couriers_returns_phone on couriers_returns (workspace_id, customer_phone) where customer_phone is not null');
    }

    public function down(): void
    {
        DB::statement('drop index if exists couriers_returns_phone');
        DB::statement('alter table couriers_returns drop column if exists customer_phone');
    }
};
