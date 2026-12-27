<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * whatsapp_webhook_accept(): stores one number's delivery that came to Trik's own Meta address, in the workspace of that number, in one
 * statement (MetaIntake), and gives back the workspace. The number is found as whatsapp_webhook_route_trik_app finds it; nothing is stored, and
 * null comes back, for a number that isn't here.
 *
 * SECURITY DEFINER because no workspace is known before the number is: like the routing functions it is narrow. It takes no workspace,
 * decides it from the number, and gives back its id only. The app's role could store the same row through the workspace it routes to.
 *
 * Additive: the release before this one doesn't know it.
 */
return new class extends Migration
{
    private const string ACCEPT = 'whatsapp_webhook_accept(uuid, timestamptz, text, text, boolean)';

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function whatsapp_webhook_accept(p_id uuid, p_received timestamptz, p_external text, p_payload text, p_only_statuses boolean)
            returns uuid
            language plpgsql volatile security definer set search_path = pg_catalog, public, pg_temp
            as $$
            declare
                v_number uuid;
                v_workspace uuid;
            begin
                select n.id, n.workspace_id into v_number, v_workspace from whatsapp_numbers n
                where n.provider = 'meta_cloud' and n.external_id = p_external and n.status = 'active'
                  and (n.meta_app_id is null or n.own_app_verified_at is null);
                if found then
                    insert into whatsapp_webhook_events (id, workspace_id, number_id, provider, payload, created_at, only_statuses)
                    values (p_id, v_workspace, v_number, 'meta_cloud', p_payload::jsonb, p_received, p_only_statuses);
                end if;
                return v_workspace;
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
