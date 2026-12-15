<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\MessageCosts\Domain\RateCard;

/**
 * What WhatsApp messages cost (#133–#136). New tables only: the previous release never reads them.
 *
 *  - message_costs_rates: Meta's rate card (reference data like addresses_districts: no workspace, no row-level
 *    security, a copy in every database, read-only for the app role; `message-costs:rate` adds rates on every one).
 *    Per market, category and the day a rate takes effect; amounts in millionths of a USD.
 *  - message_costs_daily: counters per workspace, day (the workspace's time zone), number, category, source and
 *    market, moved by one upsert per webhook batch that delivered messages. The meter, the cost report and the budget
 *    read these, never the messages.
 *  - message_costs_broadcasts: the same per broadcast (a campaign's cost).
 *  - message_costs_budgets: the monthly budget, caps per category, the hard stop and the alert levels already sent.
 *  - message_costs_alerts: each budget alert, once per workspace, month, scope and level (unique).
 * Number ids carry no foreign key: a disconnected number's costs stay in the reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table message_costs_rates (
                market varchar(32) not null,
                category varchar(16) not null check (category in ('marketing', 'utility', 'authentication', 'service')),
                effective_from date not null,
                currency char(3) not null default 'USD' check (currency = 'USD'),
                rate_micros integer not null check (rate_micros between 0 and 100000000),
                source varchar(255) not null,
                created_at timestamptz not null default now(),
                primary key (market, category, effective_from)
            )
            SQL);
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("revoke insert, update, delete, truncate on message_costs_rates from \"{$role}\"");
        }
        foreach (RateCard::RATES as $market => $rates) {
            foreach ($rates as $category => $micros) {
                DB::table('message_costs_rates')->insertOrIgnore([
                    'market' => $market, 'category' => $category, 'effective_from' => RateCard::EFFECTIVE_FROM,
                    'currency' => 'USD', 'rate_micros' => $micros, 'source' => RateCard::SOURCE,
                ]);
            }
        }

        DB::statement(<<<'SQL'
            create table message_costs_daily (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                day date not null,
                number_id uuid not null,
                category varchar(16) not null,
                source varchar(12) not null,
                market varchar(32) not null,
                billable integer not null default 0,
                free integer not null default 0,
                free_tier integer not null default 0,
                cost_micros bigint not null default 0,
                updated_at timestamptz not null default now(),
                primary key (workspace_id, day, number_id, category, source, market)
            )
            SQL);
        RowLevelSecurity::enable('message_costs_daily');

        DB::statement(<<<'SQL'
            create table message_costs_broadcasts (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                broadcast_id uuid not null,
                billable integer not null default 0,
                free integer not null default 0,
                cost_micros bigint not null default 0,
                updated_at timestamptz not null default now(),
                primary key (workspace_id, broadcast_id)
            )
            SQL);
        RowLevelSecurity::enable('message_costs_broadcasts');

        DB::statement(<<<'SQL'
            create table message_costs_budgets (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                monthly_micros bigint check (monthly_micros between 0 and 1000000000000),
                categories jsonb not null default '{}',
                hard_stop_marketing boolean not null default false,
                alerted jsonb not null default '{}',
                updated_by uuid,
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('message_costs_budgets');

        DB::statement(<<<'SQL'
            create table message_costs_alerts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                month date not null,
                scope varchar(16) not null,
                level smallint not null check (level in (50, 80, 100)),
                spent_micros bigint not null,
                limit_micros bigint not null,
                created_at timestamptz not null default now(),
                unique (workspace_id, month, scope, level)
            )
            SQL);
        RowLevelSecurity::enable('message_costs_alerts');
    }

    public function down(): void
    {
        foreach (['message_costs_alerts', 'message_costs_budgets', 'message_costs_broadcasts', 'message_costs_daily', 'message_costs_rates'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
