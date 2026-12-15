<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp onboarding and number management (#48, #52, #53, #54, #267, #268, #330).
 *
 *  - whatsapp_numbers gains its label, colour and default team (#267), the test-number flag (#268), the webhook check
 *    (#48) and its health as WhatsApp reports it (#54: quality, messaging tier, throughput, name and account status,
 *    policy flags). Nullable columns or constant defaults: catalog-only changes, whatever the table holds.
 *  - whatsapp_onboardings: one row per "connect a number" attempt (embedded/integrated signup), with the hash of its
 *    state token (CSRF for the provider's redirect), its outcome and the number it connected.
 *  - whatsapp_templates: templates made and tracked in Trik (#52), drafts included; statuses follow the provider's
 *    webhooks.
 *  - whatsapp_number_alerts: what the health check told the workspace (in-app; owners are emailed too).
 *  - whatsapp_webhook_route_waba(): routes account-level webhooks (template status, quality, account updates), which
 *    name the WABA, not a phone number id. Ids only, like the other routing functions.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table whatsapp_numbers
                add column if not exists label varchar(60),
                add column if not exists color varchar(7),
                add column if not exists default_team_id uuid references team_teams (id) on delete set null,
                add column if not exists is_test boolean not null default false,
                add column if not exists webhook_verified_at timestamptz,
                add column if not exists quality_rating varchar(10),
                add column if not exists messaging_tier varchar(20),
                add column if not exists throughput_level varchar(20),
                add column if not exists name_status varchar(30),
                add column if not exists account_status varchar(30),
                add column if not exists policy_flags jsonb not null default '[]'::jsonb,
                add column if not exists health_checked_at timestamptz,
                add column if not exists health_error varchar(255)
            SQL);
        // one test number per workspace (#268)
        DB::statement('create unique index if not exists whatsapp_numbers_one_test_idx on whatsapp_numbers (workspace_id) where is_test');
        DB::statement('create index if not exists whatsapp_numbers_waba_idx on whatsapp_numbers (provider, waba_id) where waba_id is not null');

        DB::statement(<<<'SQL'
            create table whatsapp_onboardings (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                provider varchar(20) not null,
                state_hash char(64) not null,
                status varchar(12) not null default 'pending',
                failure_code varchar(40),
                number_id uuid references whatsapp_numbers (id) on delete set null,
                started_by uuid,
                expires_at timestamptz not null,
                completed_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index whatsapp_onboardings_workspace_idx on whatsapp_onboardings (workspace_id, created_at desc)');
        RowLevelSecurity::enable('whatsapp_onboardings');

        DB::statement(<<<'SQL'
            create table whatsapp_templates (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                number_id uuid not null references whatsapp_numbers (id) on delete cascade,
                name varchar(512) not null,
                language varchar(15) not null,
                category varchar(20) not null,
                status varchar(20) not null,
                components jsonb not null,
                provider_template_id varchar(255),
                library_key varchar(60),
                rejection_reason varchar(255),
                submitted_at timestamptz,
                status_changed_at timestamptz,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz,
                unique (number_id, name, language)
            )
            SQL);
        DB::statement('create index whatsapp_templates_workspace_idx on whatsapp_templates (workspace_id, id)');
        DB::statement('create index whatsapp_templates_provider_idx on whatsapp_templates (provider_template_id) where provider_template_id is not null');
        RowLevelSecurity::enable('whatsapp_templates');

        DB::statement(<<<'SQL'
            create table whatsapp_number_alerts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                number_id uuid not null references whatsapp_numbers (id) on delete cascade,
                kind varchar(30) not null,
                data jsonb not null default '{}'::jsonb,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index whatsapp_number_alerts_number_idx on whatsapp_number_alerts (number_id, kind, created_at desc)');
        RowLevelSecurity::enable('whatsapp_number_alerts');

        DB::statement(<<<'SQL'
            create or replace function whatsapp_webhook_route_waba(p_provider varchar, p_waba varchar)
            returns table (workspace_id uuid, number_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select distinct on (n.workspace_id) n.workspace_id, n.id
                from whatsapp_numbers n
                where n.provider = p_provider and n.waba_id = p_waba and n.status = 'active'
                order by n.workspace_id, n.created_at
            $$
            SQL);
        DB::statement('revoke all on function whatsapp_webhook_route_waba(varchar, varchar) from public');
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function whatsapp_webhook_route_waba(varchar, varchar) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists whatsapp_webhook_route_waba(varchar, varchar)');
        Schema::dropIfExists('whatsapp_number_alerts');
        Schema::dropIfExists('whatsapp_templates');
        Schema::dropIfExists('whatsapp_onboardings');
        DB::statement('drop index if exists whatsapp_numbers_one_test_idx');
        DB::statement('drop index if exists whatsapp_numbers_waba_idx');
        DB::statement(<<<'SQL'
            alter table whatsapp_numbers
                drop column if exists label, drop column if exists color, drop column if exists default_team_id,
                drop column if exists is_test, drop column if exists webhook_verified_at, drop column if exists quality_rating,
                drop column if exists messaging_tier, drop column if exists throughput_level, drop column if exists name_status,
                drop column if exists account_status, drop column if exists policy_flags, drop column if exists health_checked_at,
                drop column if exists health_error
            SQL);
    }
};
