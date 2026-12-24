<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Number health alerts dismissed per person (#556 review): a member who has read an alert hides it for themselves; the
 * others still see it. On the workspace's shard next to the alerts (deleted with them, and with the workspace's copy).
 * `user_id` has no foreign key: users live on the catalog. A new table, nothing the previous release reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock their tables briefly: never queue the live release behind them
        DB::statement(<<<'SQL'
            create table if not exists whatsapp_number_alert_dismissals (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                alert_id uuid not null references whatsapp_number_alerts (id) on delete cascade,
                user_id uuid not null,
                dismissed_at timestamptz not null default now(),
                primary key (alert_id, user_id)
            )
            SQL);
        DB::statement('create index if not exists whatsapp_number_alert_dismissals_user_idx on whatsapp_number_alert_dismissals (workspace_id, user_id)');
        RowLevelSecurity::enable('whatsapp_number_alert_dismissals');
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_number_alert_dismissals');
    }
};
