<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The branch an order is routed to (#291). A nullable column without a default: adding it rewrites nothing and the
 * previous release never reads it. The foreign key is added NOT VALID (every row is null, nothing to check) so it
 * takes no long lock on orders_orders; deleting a branch sets its orders' branch back to null. Its index is built
 * concurrently in the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table orders_orders add column if not exists branch_id uuid');
        $exists = DB::selectOne("select 1 as x from pg_constraint where conname = 'orders_orders_branch_fk'");
        if ($exists === null) {
            DB::statement('alter table orders_orders add constraint orders_orders_branch_fk foreign key (branch_id) references team_branches (id) on delete set null not valid');
        }
    }

    public function down(): void
    {
        DB::statement('alter table orders_orders drop constraint if exists orders_orders_branch_fk');
        DB::statement('alter table orders_orders drop column if exists branch_id');
    }
};
