<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The inbox's productivity tools: internal notes and mentions (#62), quick replies (#64), tags and priority (#68),
 * snooze (#67) and saved views (#57). All on the workspace's shard, with row-level security; people are user ids
 * (shard tables never reference the catalog's users). Adding columns with constant defaults rewrites nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table inbox_conversations
                add column if not exists priority varchar(6) not null default 'none' check (priority in ('none', 'low', 'high', 'urgent')),
                add column if not exists snoozed_until timestamptz,
                add column if not exists snoozed_by uuid
            SQL);
        // the wake-up tick, across workspaces on the owner connection
        DB::statement('create index if not exists inbox_conversations_snoozed_idx on inbox_conversations (snoozed_until) where snoozed_until is not null');

        DB::statement(<<<'SQL'
            create table inbox_notes (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                conversation_id uuid not null references inbox_conversations (id) on delete cascade,
                author_id uuid not null,
                body text not null check (char_length(body) between 1 and 4000),
                mentions uuid[] not null default '{}',
                edited_at timestamptz,
                created_at timestamptz not null,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index inbox_notes_conversation_idx on inbox_notes (conversation_id, created_at desc, id desc)');
        DB::statement('create index inbox_notes_workspace_idx on inbox_notes (workspace_id)');
        RowLevelSecurity::enable('inbox_notes');

        DB::statement(<<<'SQL'
            create table inbox_mentions (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                note_id uuid not null references inbox_notes (id) on delete cascade,
                conversation_id uuid not null references inbox_conversations (id) on delete cascade,
                user_id uuid not null,
                author_id uuid not null,
                read_at timestamptz,
                created_at timestamptz not null,
                unique (note_id, user_id)
            )
            SQL);
        DB::statement('create index inbox_mentions_user_idx on inbox_mentions (workspace_id, user_id, created_at desc, id desc)');
        DB::statement('create index inbox_mentions_unread_idx on inbox_mentions (workspace_id, user_id) where read_at is null');
        DB::statement('create index inbox_mentions_conversation_idx on inbox_mentions (conversation_id, user_id)');
        RowLevelSecurity::enable('inbox_mentions');

        DB::statement(<<<'SQL'
            create table inbox_quick_replies (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                owner_id uuid,
                title varchar(100) not null,
                shortcut varchar(32) not null,
                body_ar text check (char_length(body_ar) <= 4096),
                body_en text check (char_length(body_en) <= 4096),
                usage_count integer not null default 0,
                last_used_at timestamptz,
                created_by uuid,
                created_at timestamptz,
                updated_at timestamptz,
                check (body_ar is not null or body_en is not null)
            )
            SQL);
        // a shortcut is unique among the shared ones, and among each person's own
        DB::statement("create unique index inbox_quick_replies_shortcut_idx on inbox_quick_replies (workspace_id, coalesce(owner_id, '00000000-0000-0000-0000-000000000000'::uuid), shortcut)");
        RowLevelSecurity::enable('inbox_quick_replies');

        DB::statement(<<<'SQL'
            create table inbox_tags (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                name varchar(40) not null,
                color varchar(10) not null,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index inbox_tags_name_idx on inbox_tags (workspace_id, lower(name))');
        RowLevelSecurity::enable('inbox_tags');

        DB::statement(<<<'SQL'
            create table inbox_conversation_tags (
                conversation_id uuid not null references inbox_conversations (id) on delete cascade,
                tag_id uuid not null references inbox_tags (id) on delete cascade,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                created_at timestamptz not null,
                primary key (conversation_id, tag_id)
            )
            SQL);
        DB::statement('create index inbox_conversation_tags_tag_idx on inbox_conversation_tags (workspace_id, tag_id, conversation_id)');
        DB::statement('create index inbox_conversation_tags_tag_fk_idx on inbox_conversation_tags (tag_id)');
        RowLevelSecurity::enable('inbox_conversation_tags');

        DB::statement(<<<'SQL'
            create table inbox_saved_views (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                user_id uuid not null,
                name varchar(60) not null,
                filters jsonb not null default '{}',
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create unique index inbox_saved_views_name_idx on inbox_saved_views (workspace_id, user_id, lower(name))');
        RowLevelSecurity::enable('inbox_saved_views');
    }

    public function down(): void
    {
        foreach (['inbox_saved_views', 'inbox_conversation_tags', 'inbox_tags', 'inbox_quick_replies', 'inbox_mentions', 'inbox_notes'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('drop index if exists inbox_conversations_snoozed_idx');
        DB::statement('alter table inbox_conversations drop column if exists priority, drop column if exists snoozed_until, drop column if exists snoozed_by');
    }
};
