<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Click-to-chat (#139, #128, #129, #243). All on the workspace's shard, under row-level security.
 *
 *  - channels_chat_links: tracked chat links (a public code, a number, a prefilled message in Arabic and English, tags,
 *    an optional campaign). The code is random (50 bits) and never changes, so a printed QR code keeps working.
 *  - channels_tracked_links: a campaign's links that become one personal short link per recipient; `secret` (hex) keys the
 *    recipient token (the phone, encrypted, never stored with the click).
 *  - channels_clicks: one row per click by a person (bots and link previews are not written). No IP: `visitor` is a
 *    salted hash of the day, IP and browser. `contact_id` only for a recognised campaign recipient.
 *  - channels_touches: entry points of a contact: a conversation started from a chat link (its ref in the message), a
 *    Click-to-WhatsApp ad (Meta's referral), a click on a campaign's personal link. The newest is the conversation's
 *    source; attribution reads them (with the campaign messages WhatsApp sent).
 *  - channels_attributions: each order's last touch within the attribution window, written once when the order arrives.
 *  - channels_website_buttons: the website chat button (one per workspace), served as a script by its public key.
 *
 * channels_link_route() finds a public code's workspace before any workspace is active (ids only, active links only).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table channels_chat_links (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                code varchar(16) not null,
                name varchar(80) not null,
                number_id uuid not null references whatsapp_numbers (id) on delete cascade,
                message jsonb not null default '{}',
                source varchar(20) check (source in ('instagram', 'facebook', 'tiktok', 'website', 'google', 'print', 'other')),
                utm jsonb not null default '{}',
                campaign_id uuid references campaigns_campaigns (id) on delete set null,
                active boolean not null default true,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index channels_chat_links_code_idx on channels_chat_links (code)');
        DB::statement('create index channels_chat_links_list_idx on channels_chat_links (workspace_id, id desc)');
        DB::statement('create index channels_chat_links_campaign_idx on channels_chat_links (campaign_id) where campaign_id is not null');
        RowLevelSecurity::enable('channels_chat_links');

        DB::statement(<<<'SQL'
            create table channels_tracked_links (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                campaign_id uuid not null references campaigns_campaigns (id) on delete cascade,
                code varchar(16) not null,
                url varchar(2000) not null,
                place varchar(10) not null check (place in ('button', 'body')),
                position smallint not null check (position between 0 and 10),
                secret char(32) not null,
                created_at timestamptz,
                updated_at timestamptz,
                unique (campaign_id, place, position)
            )
            SQL);
        DB::statement('create unique index channels_tracked_links_code_idx on channels_tracked_links (code)');
        RowLevelSecurity::enable('channels_tracked_links');

        DB::statement(<<<'SQL'
            create table channels_clicks (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                chat_link_id uuid references channels_chat_links (id) on delete cascade,
                tracked_link_id uuid references channels_tracked_links (id) on delete cascade,
                campaign_id uuid,
                contact_id uuid references contacts_contacts (id) on delete set null,
                via varchar(8) not null check (via in ('link', 'qr', 'button')),
                visitor char(32) not null,
                created_at timestamptz not null,
                check (num_nonnulls(chat_link_id, tracked_link_id) = 1)
            )
            SQL);
        DB::statement('create index channels_clicks_chat_link_idx on channels_clicks (chat_link_id, created_at) where chat_link_id is not null');
        DB::statement('create index channels_clicks_tracked_idx on channels_clicks (tracked_link_id, created_at) where tracked_link_id is not null');
        DB::statement('create index channels_clicks_campaign_idx on channels_clicks (workspace_id, campaign_id, id desc) where campaign_id is not null');
        DB::statement('create index channels_clicks_contact_idx on channels_clicks (contact_id) where contact_id is not null');
        RowLevelSecurity::enable('channels_clicks');

        DB::statement(<<<'SQL'
            create table channels_touches (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_id uuid not null references contacts_contacts (id) on delete cascade,
                kind varchar(16) not null check (kind in ('chat_link', 'ad', 'campaign_click')),
                chat_link_id uuid references channels_chat_links (id) on delete set null,
                tracked_link_id uuid references channels_tracked_links (id) on delete set null,
                campaign_id uuid,
                ad jsonb,
                message_id uuid,
                at timestamptz not null,
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create index channels_touches_contact_idx on channels_touches (workspace_id, contact_id, at desc)');
        DB::statement('create index channels_touches_chat_link_idx on channels_touches (chat_link_id) where chat_link_id is not null');
        DB::statement('create index channels_touches_campaign_idx on channels_touches (workspace_id, campaign_id) where campaign_id is not null');
        // a retried job never records a message twice
        DB::statement('create unique index channels_touches_message_idx on channels_touches (workspace_id, message_id) where message_id is not null');
        RowLevelSecurity::enable('channels_touches');

        DB::statement(<<<'SQL'
            create table channels_attributions (
                order_id uuid primary key references orders_orders (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_id uuid not null,
                kind varchar(20) not null check (kind in ('chat_link', 'ad', 'campaign_click', 'campaign_message')),
                chat_link_id uuid references channels_chat_links (id) on delete set null,
                campaign_id uuid,
                ad_source_id varchar(100),
                touched_at timestamptz not null,
                placed_at timestamptz not null,
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create index channels_attributions_chat_link_idx on channels_attributions (chat_link_id) where chat_link_id is not null');
        DB::statement('create index channels_attributions_campaign_idx on channels_attributions (workspace_id, campaign_id) where campaign_id is not null');
        RowLevelSecurity::enable('channels_attributions');

        DB::statement(<<<'SQL'
            create table channels_website_buttons (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                key varchar(24) not null,
                chat_link_id uuid not null references channels_chat_links (id) on delete restrict,
                enabled boolean not null default true,
                position varchar(5) not null default 'right' check (position in ('right', 'left')),
                colour varchar(5) not null default 'green' check (colour in ('green', 'dark', 'light')),
                greeting jsonb not null default '{}',
                language varchar(4) not null default 'auto' check (language in ('auto', 'ar', 'en')),
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index channels_website_buttons_key_idx on channels_website_buttons (key)');
        RowLevelSecurity::enable('channels_website_buttons');

        // Public codes → workspace, before any workspace is active (ids only; disabled links and buttons answer nothing).
        DB::statement(<<<'SQL'
            create or replace function channels_link_route(p_kind varchar, p_code varchar)
            returns table (workspace_id uuid, link_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select l.workspace_id, l.id from channels_chat_links l where p_kind = 'chat' and l.code = p_code and l.active
                union all
                select t.workspace_id, t.id from channels_tracked_links t where p_kind = 'tracked' and t.code = p_code
                union all
                select b.workspace_id, b.chat_link_id from channels_website_buttons b where p_kind = 'button' and b.key = p_code and b.enabled
            $$
            SQL);
        DB::statement('revoke all on function channels_link_route(varchar, varchar) from public');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function channels_link_route(varchar, varchar) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists channels_link_route(varchar, varchar)');
        foreach (['channels_website_buttons', 'channels_attributions', 'channels_touches', 'channels_clicks', 'channels_tracked_links', 'channels_chat_links'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
