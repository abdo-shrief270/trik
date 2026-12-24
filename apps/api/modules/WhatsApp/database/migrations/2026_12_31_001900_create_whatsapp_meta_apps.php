<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sellers' own Meta apps: a number on Meta's Cloud API whose webhooks are signed by the seller's app, not Trik's.
 *
 *  - whatsapp_meta_apps: one row per app and workspace. Its id is in the callback address
 *    (/webhooks/whatsapp/meta_app/{id}); the app secret and the verify token are in `credentials`, encrypted.
 *  - whatsapp_numbers.meta_app_id: the app a number's webhooks come from; null = Trik's own app, or another provider.
 *    own_app_verified_at: the first delivery signed by that app that named the number. own_app_token_expires_at: when
 *    Meta says the access token ends (null: it doesn't, or not known).
 *  - three routing functions, ids only: the seller's address, and Trik's own shared address without the numbers that
 *    receive through their own app; and one that says which workspaces already receive an account through an app.
 *
 * Additive: v1.8.0 neither reads nor writes any of it, and its routing functions are untouched.
 */
return new class extends Migration
{
    private const array FUNCTIONS = ['whatsapp_webhook_route_meta_app(uuid)', 'whatsapp_webhook_route_trik_app(varchar)', 'whatsapp_webhook_route_trik_waba(varchar)', 'whatsapp_meta_app_workspaces(varchar, varchar)'];

    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'");
        DB::statement(<<<'SQL'
            create table whatsapp_meta_apps (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                app_id varchar(25) not null,
                credentials text not null,
                callback_mode varchar(10) not null default 'manual' check (callback_mode in ('automatic', 'manual')),
                callback_error varchar(40),
                callback_confirmed_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz,
                unique (workspace_id, app_id)
            )
            SQL);
        RowLevelSecurity::enable('whatsapp_meta_apps');

        DB::statement(<<<'SQL'
            alter table whatsapp_numbers
                add column if not exists meta_app_id uuid references whatsapp_meta_apps (id) on delete set null,
                add column if not exists own_app_verified_at timestamptz,
                add column if not exists own_app_token_expires_at timestamptz
            SQL);

        DB::statement(<<<'SQL'
            create or replace function whatsapp_webhook_route_meta_app(p_app uuid)
            returns table (workspace_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select a.workspace_id from whatsapp_meta_apps a
                where a.id = p_app and exists (
                    select 1 from whatsapp_numbers n
                    where n.workspace_id = a.workspace_id and n.meta_app_id = a.id and n.provider = 'meta_cloud' and n.status = 'active'
                )
            $$
            SQL);
        // A number that moved to the seller's own app keeps receiving through Trik's until the first delivery of its own.
        DB::statement(<<<'SQL'
            create or replace function whatsapp_webhook_route_trik_app(p_external varchar)
            returns table (workspace_id uuid, number_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select n.workspace_id, n.id from whatsapp_numbers n
                where n.provider = 'meta_cloud' and n.external_id = p_external and n.status = 'active'
                  and (n.meta_app_id is null or n.own_app_verified_at is null)
            $$
            SQL);
        DB::statement(<<<'SQL'
            create or replace function whatsapp_webhook_route_trik_waba(p_waba varchar)
            returns table (workspace_id uuid, number_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select distinct on (n.workspace_id) n.workspace_id, n.id from whatsapp_numbers n
                where n.provider = 'meta_cloud' and n.waba_id = p_waba and n.status = 'active'
                  and (n.meta_app_id is null or n.own_app_verified_at is null)
                order by n.workspace_id, n.created_at
            $$
            SQL);

        // Meta keeps one address per app and business account: a second workspace on both would silence the first.
        DB::statement(<<<'SQL'
            create or replace function whatsapp_meta_app_workspaces(p_app varchar, p_waba varchar)
            returns table (workspace_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select distinct a.workspace_id from whatsapp_meta_apps a
                join whatsapp_numbers n on n.meta_app_id = a.id and n.workspace_id = a.workspace_id
                where a.app_id = p_app and n.waba_id = p_waba and n.provider = 'meta_cloud' and n.status = 'active'
            $$
            SQL);

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        foreach (self::FUNCTIONS as $function) {
            DB::statement("revoke all on function {$function} from public");
            if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
                DB::statement("grant execute on function {$function} to \"{$role}\"");
            }
        }
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $function) {
            DB::statement("drop function if exists {$function}");
        }
        DB::statement('alter table whatsapp_numbers drop column if exists meta_app_id, drop column if exists own_app_verified_at, drop column if exists own_app_token_expires_at');
        DB::statement('drop table if exists whatsapp_meta_apps');
    }
};
