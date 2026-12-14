<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns v1 (#123): one template from one number to the workspace's audience (ContactConsents::audience), now or at
 * a time. The campaign's id is its broadcast id in WhatsApp (whatsapp_broadcast_sends, whatsapp_broadcast_stats).
 *
 * `template_category` is the category the number's template has (marketing or utility, refreshed at every check: Meta
 * can re-categorise a template); it decides the audience's purpose. `created_by` / `updated_by` are team members
 * (users.id in the catalog): no foreign key, shard tables never reference the catalog (ADR 0015).
 * The partial indexes serve the scheduler tick (due campaigns, campaigns sending) on every shard.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table campaigns_campaigns (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(120) not null,
                number_id uuid not null references whatsapp_numbers (id) on delete cascade,
                template_name varchar(512) not null,
                template_language varchar(16) not null,
                template_category varchar(16) not null check (template_category in ('marketing', 'utility')),
                template_components jsonb not null default '[]',
                status varchar(16) not null default 'draft'
                    check (status in ('draft', 'scheduled', 'sending', 'completed', 'cancelled', 'failed')),
                schedule_at timestamptz,
                deferred_for_quiet_hours boolean not null default false,
                audience_count integer,
                failure jsonb,
                scheduled_at timestamptz,
                started_at timestamptz,
                completed_at timestamptz,
                cancelled_at timestamptz,
                failed_at timestamptz,
                created_by uuid,
                updated_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                check (status <> 'scheduled' or schedule_at is not null)
            )
            SQL);
        DB::statement('create index campaigns_campaigns_workspace_idx on campaigns_campaigns (workspace_id, id desc)');
        DB::statement("create index campaigns_campaigns_due_idx on campaigns_campaigns (schedule_at) where status = 'scheduled'");
        DB::statement("create index campaigns_campaigns_sending_idx on campaigns_campaigns (workspace_id) where status = 'sending'");
        RowLevelSecurity::enable('campaigns_campaigns');
    }

    public function down(): void
    {
        Schema::dropIfExists('campaigns_campaigns');
    }
};
