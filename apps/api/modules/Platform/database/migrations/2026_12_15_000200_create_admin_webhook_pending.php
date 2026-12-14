<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * admin_webhook_pending(cap): the webhook backlog alert's reading (`webhooks.backlog`, platform:watch), on each shard:
 * per source (whatsapp, commerce), the deliveries still to process (parked ones, which gave up after 5 attempts, aside),
 * counted up to `cap`, and the oldest one's time. Both read the partial `*_pending_idx` indexes (processed_at is null):
 * bounded by the backlog, never the whole table. Counts and a time only.
 *
 * SECURITY DEFINER, owned by the owner role, granted to the app role, like admin_webhook_backlog().
 */
return new class extends Migration
{
    private const string FUNCTION = 'admin_webhook_pending(integer)';

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin_webhook_pending(cap integer)
            returns table (source text, pending bigint, oldest_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, public as $$
                select 'whatsapp',
                       (select count(*) from (select 1 from whatsapp_webhook_events
                            where processed_at is null and attempts < 5 limit greatest(cap, 1)) w),
                       (select min(created_at) from whatsapp_webhook_events where processed_at is null and attempts < 5)
                union all
                select 'commerce',
                       (select count(*) from (select 1 from commerce_webhook_events
                            where processed_at is null and attempts < 5 limit greatest(cap, 1)) c),
                       (select min(created_at) from commerce_webhook_events where processed_at is null and attempts < 5)
            $$
            SQL);

        DB::statement('revoke all on function '.self::FUNCTION.' from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement('grant execute on function '.self::FUNCTION." to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists '.self::FUNCTION);
    }
};
