<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Billing data that is not one workspace's (ADR 0015 homes: the catalog). Every database gets the same schema; only
 * the catalog's rows are used.
 *
 * - billing_coupons: partner and promotion codes staff create in Trik HQ (#292): a percent or a fixed amount off the
 *   plan's price, once, for N invoices or forever, with an expiry and a cap on uses (`used_count`, raised atomically).
 * - billing_coupon_redemptions: who used which code, once per workspace (row-level security: a workspace sees its own).
 * - billing_contacts: the organization's billing contact (#371): printed on every workspace's invoices.
 * - billing_invoice_numbers: the invoice number sequence (one, on the catalog: numbers are unique across shards).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table billing_coupons (
                id uuid primary key,
                code varchar(40) not null unique check (code = upper(code)),
                kind varchar(8) not null check (kind in ('percent', 'fixed')),
                value integer not null check (value > 0 and (kind <> 'percent' or value <= 100)),
                duration varchar(10) not null check (duration in ('once', 'repeating', 'forever')),
                duration_months integer check (duration <> 'repeating' or duration_months between 1 and 36),
                plans jsonb,
                partner varchar(120),
                expires_at timestamptz,
                max_uses integer check (max_uses is null or max_uses > 0),
                used_count integer not null default 0,
                active boolean not null default true,
                created_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                check (max_uses is null or used_count <= max_uses)
            )
            SQL);

        DB::statement(<<<'SQL'
            create table billing_coupon_redemptions (
                id uuid primary key,
                coupon_id uuid not null references billing_coupons (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                redeemed_at timestamptz not null default now(),
                unique (coupon_id, workspace_id)
            )
            SQL);
        RowLevelSecurity::enable('billing_coupon_redemptions');

        DB::statement(<<<'SQL'
            create table billing_contacts (
                organization_id uuid primary key references workspaces_organizations (id) on delete cascade,
                email varchar(255) not null,
                company_name varchar(160),
                tax_id varchar(40),
                address varchar(500),
                updated_by uuid,
                updated_at timestamptz not null default now()
            )
            SQL);

        DB::statement('create sequence if not exists billing_invoice_numbers');
    }

    public function down(): void
    {
        DB::statement('drop sequence if exists billing_invoice_numbers');
        foreach (['billing_contacts', 'billing_coupon_redemptions', 'billing_coupons'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
