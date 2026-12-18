<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * More channels (WP26: #81, #82, #274, #254, #275). All on the workspace's shard, under row-level security.
 *
 *  - channels_accounts: what a workspace talks through besides WhatsApp: a Facebook Page (`messenger`), an Instagram
 *    professional account (`instagram`, sent through its Page) or a website chat widget (`webchat`). `external_id` is
 *    the Page id, the Instagram account id, or the widget's public key. Page tokens are encrypted (`credentials`).
 *  - channels_identities: a person on one account (Instagram-scoped id, Page-scoped id, web visitor). `contact_id` is
 *    the customer a person on the team linked it to (never automatic); `suggested_contact_id` what a WhatsApp hand-off
 *    proved (the visitor sent the hand-off's ref from that WhatsApp number).
 *  - channels_messages: the messages of those identities, both directions (WhatsApp keeps its own partitioned log).
 *  - channels_meta_events: raw Meta deliveries (Messenger, Instagram), one per webhook entry and workspace, drained on
 *    the queue and pruned after 30 days.
 *  - channels_comments, channels_comment_rules: comments on posts and ads (#274) and the rules that answer them,
 *    publicly or with one private message per comment (#254).
 *  - channels_handoffs: the website chat's "continue on WhatsApp" (#275): a code in the wa.me message, claimed when the
 *    customer sends it.
 *  - channels_connect_sessions: the Facebook Login for Business flow that connects Pages (state hashed, user token
 *    encrypted, expires after an hour).
 *
 * channels_account_route() finds an account's workspace before any workspace is active (ids only, active accounts).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table channels_accounts (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                kind varchar(10) not null check (kind in ('messenger', 'instagram', 'webchat')),
                external_id varchar(64) not null,
                page_id varchar(64),
                name varchar(120) not null,
                username varchar(120),
                credentials text,
                settings jsonb not null default '{}',
                status varchar(12) not null default 'active' check (status in ('active', 'disconnected')),
                connected_by uuid,
                connected_at timestamptz,
                disconnected_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        // one active account per Page, Instagram account or widget key (on this shard; other shards are asked first)
        DB::statement("create unique index channels_accounts_external_idx on channels_accounts (kind, external_id) where status = 'active'");
        DB::statement('create index channels_accounts_list_idx on channels_accounts (workspace_id, kind, created_at)');
        RowLevelSecurity::enable('channels_accounts');

        DB::statement(<<<'SQL'
            create table channels_identities (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid not null references channels_accounts (id) on delete cascade,
                channel varchar(10) not null check (channel in ('messenger', 'instagram', 'webchat')),
                external_id varchar(128) not null,
                name varchar(120),
                username varchar(120),
                contact_id uuid references contacts_contacts (id) on delete set null,
                linked_by uuid,
                linked_at timestamptz,
                suggested_contact_id uuid references contacts_contacts (id) on delete set null,
                last_inbound_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz,
                unique (account_id, external_id)
            )
            SQL);
        DB::statement('create index channels_identities_contact_idx on channels_identities (workspace_id, contact_id) where contact_id is not null');
        RowLevelSecurity::enable('channels_identities');

        DB::statement(<<<'SQL'
            create table channels_messages (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid not null references channels_accounts (id) on delete cascade,
                identity_id uuid not null references channels_identities (id) on delete cascade,
                channel varchar(10) not null check (channel in ('messenger', 'instagram', 'webchat')),
                direction varchar(3) not null check (direction in ('in', 'out')),
                type varchar(20) not null,
                body jsonb not null default '{}',
                provider_message_id varchar(200),
                status varchar(10) not null check (status in ('queued', 'sent', 'delivered', 'read', 'failed', 'received')),
                error jsonb,
                tag varchar(20) check (tag in ('human_agent')),
                sent_by uuid,
                automatic boolean not null default false,
                sent_at timestamptz,
                read_at timestamptz,
                created_at timestamptz not null,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index channels_messages_identity_idx on channels_messages (workspace_id, identity_id, created_at desc, id desc)');
        // Meta redelivers: a message id is written once (echoes of what Trik sent find the row it already has)
        DB::statement('create unique index channels_messages_provider_idx on channels_messages (account_id, provider_message_id) where provider_message_id is not null');
        RowLevelSecurity::enable('channels_messages');

        DB::statement(<<<'SQL'
            create table channels_meta_events (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid not null references channels_accounts (id) on delete cascade,
                payload jsonb not null,
                status varchar(10) not null default 'pending' check (status in ('pending', 'done', 'failed', 'ignored')),
                attempts smallint not null default 0,
                error varchar(300),
                created_at timestamptz not null,
                processed_at timestamptz
            )
            SQL);
        DB::statement("create index channels_meta_events_pending_idx on channels_meta_events (workspace_id, created_at) where status = 'pending'");
        DB::statement('create index channels_meta_events_prune_idx on channels_meta_events (created_at)');
        RowLevelSecurity::enable('channels_meta_events');

        DB::statement(<<<'SQL'
            create table channels_comment_rules (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid references channels_accounts (id) on delete cascade,
                name varchar(80) not null,
                keywords jsonb not null default '[]',
                post_ids jsonb not null default '[]',
                private_reply varchar(1000),
                public_replies jsonb not null default '[]',
                active boolean not null default true,
                position smallint not null default 0,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz,
                check (private_reply is not null or public_replies <> '[]'::jsonb)
            )
            SQL);
        DB::statement('create index channels_comment_rules_list_idx on channels_comment_rules (workspace_id, position, id)');
        RowLevelSecurity::enable('channels_comment_rules');

        DB::statement(<<<'SQL'
            create table channels_comments (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                account_id uuid not null references channels_accounts (id) on delete cascade,
                channel varchar(10) not null check (channel in ('facebook', 'instagram')),
                comment_id varchar(100) not null,
                post_id varchar(100),
                parent_id varchar(100),
                author_id varchar(100),
                author_name varchar(120),
                text varchar(8000),
                status varchar(10) not null default 'open' check (status in ('open', 'done')),
                is_hidden boolean not null default false,
                rule_id uuid references channels_comment_rules (id) on delete set null,
                rule_outcome varchar(20),
                private_reply_at timestamptz,
                private_reply_by uuid,
                private_reply_text varchar(1000),
                private_reply_message_id varchar(200),
                public_reply_at timestamptz,
                public_reply_by uuid,
                public_reply_text varchar(1000),
                public_reply_id varchar(100),
                commented_at timestamptz not null,
                created_at timestamptz,
                updated_at timestamptz,
                unique (account_id, comment_id)
            )
            SQL);
        DB::statement('create index channels_comments_list_idx on channels_comments (workspace_id, status, commented_at desc, id desc)');
        DB::statement('create index channels_comments_author_idx on channels_comments (account_id, author_id, post_id, private_reply_at) where private_reply_at is not null');
        RowLevelSecurity::enable('channels_comments');

        DB::statement(<<<'SQL'
            create table channels_handoffs (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                identity_id uuid not null references channels_identities (id) on delete cascade,
                chat_link_id uuid not null references channels_chat_links (id) on delete cascade,
                code varchar(16) not null,
                contact_id uuid references contacts_contacts (id) on delete set null,
                claimed_at timestamptz,
                expires_at timestamptz not null,
                created_at timestamptz not null
            )
            SQL);
        DB::statement('create unique index channels_handoffs_code_idx on channels_handoffs (code)');
        DB::statement('create index channels_handoffs_identity_idx on channels_handoffs (identity_id, created_at)');
        RowLevelSecurity::enable('channels_handoffs');

        DB::statement(<<<'SQL'
            create table channels_connect_sessions (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                state_hash char(64) not null,
                status varchar(10) not null default 'pending' check (status in ('pending', 'authorized', 'done', 'failed')),
                user_token text,
                pages jsonb not null default '[]',
                failure_code varchar(60),
                created_by uuid,
                expires_at timestamptz not null,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('channels_connect_sessions');

        // An account's workspace before any workspace is active: ids only, active accounts only.
        DB::statement(<<<'SQL'
            create or replace function channels_account_route(p_kind varchar, p_external_id varchar)
            returns table (workspace_id uuid, account_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as $$
                select a.workspace_id, a.id from channels_accounts a
                where a.kind = p_kind and a.external_id = p_external_id and a.status = 'active'
            $$
            SQL);
        DB::statement('revoke all on function channels_account_route(varchar, varchar) from public');

        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role !== '' && preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("grant execute on function channels_account_route(varchar, varchar) to \"{$role}\"");
        }
    }

    public function down(): void
    {
        DB::statement('drop function if exists channels_account_route(varchar, varchar)');
        foreach (['channels_connect_sessions', 'channels_handoffs', 'channels_comments', 'channels_comment_rules', 'channels_meta_events', 'channels_messages', 'channels_identities', 'channels_accounts'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
