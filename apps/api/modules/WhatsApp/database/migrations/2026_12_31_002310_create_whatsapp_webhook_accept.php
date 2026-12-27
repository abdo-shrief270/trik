<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * whatsapp_webhook_accept(): stores the deliveries that came to Trik's own Meta address, each in the workspace of its number, in one
 * statement (MetaIntake). The number is found as whatsapp_webhook_route_trik_app finds it; a number that isn't here is left out.
 *
 * SECURITY DEFINER because no workspace is known before the number is: like the routing functions it is narrow. It takes no workspace,
 * decides it from the number, and gives back ids only. The app's role could store the same rows through the workspace it routes to.
 *
 * Additive: the release before this one doesn't know it.
 */
return new class extends Migration
{
    private const string ACCEPT = 'whatsapp_webhook_accept(uuid[], timestamptz[], text[], text[], boolean[])';

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function whatsapp_webhook_accept(p_ids uuid[], p_received timestamptz[], p_externals text[], p_payloads text[], p_only_statuses boolean[])
            returns setof uuid
            language plpgsql volatile security definer set search_path = pg_catalog, public, pg_temp
            as $$
            begin
                return query
                insert into whatsapp_webhook_events (id, workspace_id, number_id, provider, payload, created_at, only_statuses)
                select g.id, n.workspace_id, n.id, 'meta_cloud', g.payload::jsonb, g.received_at, g.only_statuses
                from unnest(p_ids, p_received, p_externals, p_payloads, p_only_statuses) with ordinality as g (id, received_at, external_id, payload, only_statuses, place)
                join whatsapp_numbers n on n.provider = 'meta_cloud' and n.external_id = g.external_id and n.status = 'active'
                    and (n.meta_app_id is null or n.own_app_verified_at is null)
                order by g.place
                on conflict (id, created_at) do nothing
                returning workspace_id;
            end
            $$
            SQL);
        DB::statement('revoke all on function '.self::ACCEPT.' from public');
        $app = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($app !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $app) === 1) {
            DB::statement('grant execute on function '.self::ACCEPT." to \"{$app}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists '.self::ACCEPT);
    }
};
