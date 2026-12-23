<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A notification can lead to a WhatsApp template (W64: "Meta approved a template"). The check only gets wider, so the
 * release before keeps writing; added without a scan, then validated without blocking writes.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->replace("'conversation', 'order', 'campaign', 'template'");
    }

    public function down(): void
    {
        DB::statement("delete from notifications_items where target_type = 'template'");
        $this->replace("'conversation', 'order', 'campaign'");
    }

    private function replace(string $types): void
    {
        DB::transaction(function () use ($types): void {
            DB::statement("set local lock_timeout = '5s'"); // never queue the live release behind a waiting lock
            DB::statement('alter table notifications_items drop constraint if exists notifications_items_target_type_check');
            DB::statement("alter table notifications_items add constraint notifications_items_target_type_check check (target_type in ({$types})) not valid");
        });
        DB::statement('alter table notifications_items validate constraint notifications_items_target_type_check');
    }
};
