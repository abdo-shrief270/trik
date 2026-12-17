<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The developer platform (WP24: #286, #285, #287, #208). New tables and functions only: the previous release never reads
 * them, so it keeps working on this schema.
 *
 *  - developer_api_keys: workspace keys (`trk_dev_…` live, `trk_test_…` sandbox), SHA-256 only, scopes, an optional IP
 *    allow-list, per-key limits; developer_key_route() finds the workspace from a hash before any workspace is active
 *    (ids only, live keys only).
 *  - developer_api_usage: requests per key and month (the Redis counter, written back at most once a minute per key).
 *  - developer_webhook_subscriptions / developer_webhook_deliveries: signed webhooks per event type, the delivery log.
 *  - developer_otp_codes: one-time codes (hashed with HMAC; never the code), attempts and expiry.
 *  - admin_developer_usage(): what Trik HQ sees of a workspace's keys and webhooks (prefixes, counts, hosts; no secrets).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table developer_api_keys (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(80) not null,
                prefix varchar(24) not null,
                key_hash char(64) not null unique,
                mode varchar(8) not null default 'live',
                scopes jsonb not null default '[]'::jsonb,
                ip_allowlist jsonb,
                rate_limit_per_minute integer,
                monthly_quota integer,
                created_by uuid,
                last_used_at timestamptz,
                last_used_ip varchar(45),
                expires_at timestamptz,
                revoked_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index developer_api_keys_ws_idx on developer_api_keys (workspace_id, created_at desc)');
        RowLevelSecurity::enable('developer_api_keys');

        DB::statement(<<<'SQL'
            create table developer_api_usage (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                key_id uuid not null references developer_api_keys (id) on delete cascade,
                month date not null,
                requests bigint not null default 0,
                updated_at timestamptz not null default now(),
                primary key (key_id, month)
            )
            SQL);
        DB::statement('create index developer_api_usage_ws_idx on developer_api_usage (workspace_id, month)');
        RowLevelSecurity::enable('developer_api_usage');

        DB::statement(<<<'SQL'
            create table developer_webhook_subscriptions (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                url text not null,
                secret text not null,
                events jsonb not null default '[]'::jsonb,
                description varchar(120),
                source varchar(8) not null default 'app',
                key_id uuid references developer_api_keys (id) on delete set null,
                active boolean not null default true,
                consecutive_failures integer not null default 0,
                failing_since timestamptz,
                disabled_at timestamptz,
                disabled_reason varchar(40),
                last_delivery_at timestamptz,
                created_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index developer_webhook_subscriptions_ws_idx on developer_webhook_subscriptions (workspace_id, created_at)');
        DB::statement('create index developer_webhook_subscriptions_key_idx on developer_webhook_subscriptions (key_id) where key_id is not null');
        RowLevelSecurity::enable('developer_webhook_subscriptions');

        DB::statement(<<<'SQL'
            create table developer_webhook_deliveries (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                subscription_id uuid not null references developer_webhook_subscriptions (id) on delete cascade,
                event varchar(40) not null,
                event_id uuid not null,
                payload jsonb not null,
                status varchar(16) not null default 'pending',
                attempts smallint not null default 0,
                next_attempt_at timestamptz,
                response_status smallint,
                response_excerpt varchar(300),
                error varchar(120),
                duration_ms integer,
                delivered_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement("create index developer_webhook_deliveries_due_idx on developer_webhook_deliveries (next_attempt_at) where status = 'pending'");
        DB::statement('create index developer_webhook_deliveries_log_idx on developer_webhook_deliveries (subscription_id, id desc)');
        DB::statement('create index developer_webhook_deliveries_age_idx on developer_webhook_deliveries (created_at)');
        RowLevelSecurity::enable('developer_webhook_deliveries');

        DB::statement(<<<'SQL'
            create table developer_otp_codes (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                key_id uuid references developer_api_keys (id) on delete set null,
                phone varchar(20) not null,
                code_hash char(64) not null,
                channel varchar(8) not null,
                language varchar(2) not null default 'ar',
                sms_fallback boolean not null default false,
                sandbox boolean not null default false,
                status varchar(12) not null default 'pending',
                attempts smallint not null default 0,
                max_attempts smallint not null,
                message_id uuid,
                expires_at timestamptz not null,
                fell_back_at timestamptz,
                verified_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index developer_otp_codes_phone_idx on developer_otp_codes (workspace_id, phone, created_at desc)');
        DB::statement("create index developer_otp_codes_message_idx on developer_otp_codes (message_id) where status = 'pending' and message_id is not null");
        DB::statement('create index developer_otp_codes_age_idx on developer_otp_codes (created_at)');
        RowLevelSecurity::enable('developer_otp_codes');

        DB::statement(<<<'SQL'
            create or replace function developer_key_route(p_hash varchar)
            returns table (workspace_id uuid, key_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$ select k.workspace_id, k.id from developer_api_keys k
                  where k.key_hash = p_hash and k.revoked_at is null and (k.expires_at is null or k.expires_at > now()) $$
            SQL);

        // Trik HQ (#286): a workspace's keys and webhooks as metadata (prefix, scopes, usage; the webhook's host only)
        DB::statement(<<<'SQL'
            create or replace function admin_developer_usage(p_ws uuid)
            returns jsonb language sql stable security definer set search_path = pg_catalog, public as $$
              select jsonb_build_object(
                'keys', coalesce((select jsonb_agg(jsonb_build_object(
                    'id', k.id, 'name', k.name, 'prefix', k.prefix, 'mode', k.mode, 'scopes', k.scopes,
                    'rate_limit_per_minute', k.rate_limit_per_minute, 'monthly_quota', k.monthly_quota,
                    'ip_allowlist', k.ip_allowlist is not null, 'created_at', k.created_at, 'last_used_at', k.last_used_at,
                    'expires_at', k.expires_at, 'revoked_at', k.revoked_at,
                    'requests_this_month', coalesce((select u.requests from developer_api_usage u where u.key_id = k.id and u.month = date_trunc('month', now() at time zone 'UTC')::date), 0),
                    'requests_last_month', coalesce((select u.requests from developer_api_usage u where u.key_id = k.id and u.month = (date_trunc('month', now() at time zone 'UTC') - interval '1 month')::date), 0)
                  ) order by k.created_at desc) from developer_api_keys k where k.workspace_id = p_ws), '[]'::jsonb),
                'webhooks', coalesce((select jsonb_agg(jsonb_build_object(
                    'id', s.id, 'host', substring(s.url from '^https://([^/:?#]+)'), 'events', s.events, 'source', s.source,
                    'active', s.active, 'consecutive_failures', s.consecutive_failures, 'disabled_reason', s.disabled_reason,
                    'last_delivery_at', s.last_delivery_at,
                    'failed_last_day', (select count(*) from developer_webhook_deliveries d where d.subscription_id = s.id and d.status = 'failed' and d.created_at > now() - interval '1 day')
                  ) order by s.created_at) from developer_webhook_subscriptions s where s.workspace_id = p_ws), '[]'::jsonb)
              )
            $$
            SQL);

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        foreach (['developer_key_route(varchar)', 'admin_developer_usage(uuid)'] as $fn) {
            DB::statement("revoke all on function {$fn} from public");
            if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
                DB::statement("grant execute on function {$fn} to \"{$role}\"");
            }
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists admin_developer_usage(uuid)');
        DB::statement('drop function if exists developer_key_route(varchar)');
        foreach (['developer_otp_codes', 'developer_webhook_deliveries', 'developer_webhook_subscriptions', 'developer_api_usage', 'developer_api_keys'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
