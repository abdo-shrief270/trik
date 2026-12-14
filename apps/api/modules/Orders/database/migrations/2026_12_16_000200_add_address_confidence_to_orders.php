<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Address confidence (#110) on orders: the score (0–100, null until scored) and what the normaliser read (#109):
 * reasons, the district, the parsed fields as a suggestion, a location pin. Nullable columns without a default:
 * adding them rewrites nothing, whatever the size of the table; older orders are scored when their address changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table orders_orders add column if not exists address_confidence smallint, add column if not exists address_check jsonb');
    }

    public function down(): void
    {
        DB::statement('alter table orders_orders drop column if exists address_check, drop column if exists address_confidence');
    }
};
