<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Orders live on the workspace's shard, users in the catalog (ADR 0015): a shard can't check a key into another
 * database. The columns stay (ids of catalog users, shown as "unknown" if the user is gone).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table orders_orders drop constraint if exists orders_orders_owner_id_fkey');
        DB::statement('alter table orders_events drop constraint if exists orders_events_actor_id_fkey');
    }

    public function down(): void
    {
        DB::statement('alter table orders_orders add constraint orders_orders_owner_id_fkey foreign key (owner_id) references users(id) on delete set null');
        DB::statement('alter table orders_events add constraint orders_events_actor_id_fkey foreign key (actor_id) references users(id) on delete set null');
    }
};
