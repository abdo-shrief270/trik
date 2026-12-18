<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The AI assistant and AI agent (WP22: #233, #232, #234, #256–#265). New tables only: the previous release never reads
 * them. All on the workspace's shard, all with row-level security.
 *
 *  - ai_settings: the agent's persona, rules, allowed actions and the monthly AI budget (one row per workspace).
 *  - ai_usage: tokens and cost per workspace, month (UTC) and feature, moved by one upsert per model call; the budget
 *    reads these. Money in millionths of a USD (as MessageCosts: token prices have more decimals than cents).
 *  - ai_knowledge_sources / ai_knowledge_chunks: what the agent may answer from, chunked, with an embedding per chunk.
 *    Embeddings are `real[]` (unit length, so the dot product is the cosine): CI's postgres:19-alpine has no pgvector.
 *    Retrieval computes the dot product in SQL over the workspace's chunks of the same embedding model (bounded by
 *    AI_KNOWLEDGE_MAX_CHUNKS per workspace). A later migration can add a `vector` column and an HNSW index.
 *  - ai_conversations: the agent's state per inbox conversation (active, paused by a person, handed off) and the
 *    hand-off summary. The contact's phone is kept for privacy requests and for pausing on a person's reply.
 *  - ai_answers: every turn the agent took for a customer message (unique per inbound message: a retried job never
 *    answers twice), with its sources, tool calls, outcome, cost and the human review (#264).
 *  - ai_actions: the audit trail of every AI action (each tool call, each assist request), with redacted input.
 *  - ai_transcripts: voice note transcripts per message (#232, #258).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table ai_settings (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                agent_enabled boolean not null default false,
                brand_name varchar(120),
                tone varchar(16) not null default 'friendly' check (tone in ('friendly', 'formal', 'playful', 'concise')),
                greeting jsonb not null default '{}',
                handoff_message jsonb not null default '{}',
                reply_language varchar(16) not null default 'match' check (reply_language in ('match', 'ar', 'en')),
                dialect varchar(16) not null default 'match' check (dialect in ('match', 'egyptian', 'gulf', 'levantine', 'msa')),
                instructions text,
                escalation_topics jsonb not null default '[]',
                allowed_actions jsonb not null default '[]',
                use_catalog boolean not null default true,
                handoff_team_id uuid,
                max_turns smallint not null default 12 check (max_turns between 1 and 50),
                monthly_budget_micros bigint check (monthly_budget_micros between 0 and 100000000000),
                updated_by uuid,
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('ai_settings');

        DB::statement(<<<'SQL'
            create table ai_usage (
                workspace_id uuid not null references workspaces (id) on delete cascade,
                month date not null,
                feature varchar(24) not null,
                calls integer not null default 0,
                input_tokens bigint not null default 0,
                output_tokens bigint not null default 0,
                audio_seconds integer not null default 0,
                cost_micros bigint not null default 0,
                updated_at timestamptz not null default now(),
                primary key (workspace_id, month, feature)
            )
            SQL);
        RowLevelSecurity::enable('ai_usage');

        DB::statement(<<<'SQL'
            create table ai_knowledge_sources (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                kind varchar(16) not null check (kind in ('url', 'document', 'faq', 'answer')),
                title varchar(255) not null,
                url varchar(2048),
                media_id uuid,
                question text,
                answer text,
                status varchar(16) not null default 'pending' check (status in ('pending', 'ready', 'failed')),
                error varchar(64),
                chunk_count integer not null default 0,
                content_hash char(64),
                answer_id uuid,
                created_by uuid,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                refreshed_at timestamptz
            )
            SQL);
        DB::statement('create index ai_knowledge_sources_ws_created on ai_knowledge_sources (workspace_id, created_at desc, id desc)');
        RowLevelSecurity::enable('ai_knowledge_sources');

        DB::statement(<<<'SQL'
            create table ai_knowledge_chunks (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                source_id uuid not null references ai_knowledge_sources (id) on delete cascade,
                position integer not null,
                content text not null,
                embedding_model varchar(64) not null,
                embedding real[] not null,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index ai_knowledge_chunks_ws_model on ai_knowledge_chunks (workspace_id, embedding_model)');
        DB::statement('create index ai_knowledge_chunks_source on ai_knowledge_chunks (source_id, position)');
        RowLevelSecurity::enable('ai_knowledge_chunks');

        DB::statement(<<<'SQL'
            create table ai_conversations (
                conversation_id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                contact_id uuid not null,
                contact_phone varchar(32) not null,
                state varchar(16) not null default 'active' check (state in ('active', 'paused', 'handed_off')),
                reason varchar(48),
                summary text,
                turns integer not null default 0,
                paused_by uuid,
                changed_at timestamptz not null default now(),
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index ai_conversations_ws_phone on ai_conversations (workspace_id, contact_phone)');
        DB::statement('create index ai_conversations_ws_changed on ai_conversations (workspace_id, changed_at)');
        RowLevelSecurity::enable('ai_conversations');

        DB::statement(<<<'SQL'
            create table ai_answers (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                conversation_id uuid not null,
                contact_phone varchar(32) not null,
                inbound_message_id uuid not null,
                message_id uuid,
                customer_text text,
                reply text,
                language varchar(8),
                dialect varchar(16),
                sources jsonb not null default '[]',
                tools jsonb not null default '[]',
                outcome varchar(16) not null default 'pending' check (outcome in ('pending', 'replied', 'handed_off', 'skipped', 'failed')),
                reason varchar(48),
                input_tokens integer not null default 0,
                output_tokens integer not null default 0,
                cost_micros bigint not null default 0,
                rating smallint check (rating in (-1, 1)),
                review_status varchar(16) not null default 'pending' check (review_status in ('pending', 'approved', 'corrected', 'rejected')),
                corrected_text text,
                reviewed_by uuid,
                reviewed_at timestamptz,
                created_at timestamptz not null default now(),
                unique (workspace_id, inbound_message_id)
            )
            SQL);
        DB::statement('create index ai_answers_ws_created on ai_answers (workspace_id, created_at desc, id desc)');
        DB::statement('create index ai_answers_ws_review on ai_answers (workspace_id, review_status, created_at desc) where outcome = \'replied\'');
        DB::statement('create index ai_answers_ws_phone on ai_answers (workspace_id, contact_phone)');
        RowLevelSecurity::enable('ai_answers');

        DB::statement(<<<'SQL'
            create table ai_actions (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                answer_id uuid,
                conversation_id uuid,
                actor varchar(8) not null check (actor in ('agent', 'person')),
                user_id uuid,
                action varchar(32) not null,
                status varchar(16) not null check (status in ('ok', 'refused', 'error')),
                code varchar(48),
                input jsonb not null default '{}',
                result jsonb not null default '{}',
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index ai_actions_ws_created on ai_actions (workspace_id, created_at desc)');
        DB::statement('create index ai_actions_answer on ai_actions (answer_id) where answer_id is not null');
        RowLevelSecurity::enable('ai_actions');

        DB::statement(<<<'SQL'
            create table ai_transcripts (
                message_id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                media_id uuid not null,
                contact_phone varchar(32) not null,
                status varchar(16) not null check (status in ('done', 'failed')),
                language varchar(8),
                text text,
                error varchar(48),
                seconds integer not null default 0,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index ai_transcripts_ws_phone on ai_transcripts (workspace_id, contact_phone)');
        RowLevelSecurity::enable('ai_transcripts');
    }

    public function down(): void
    {
        foreach (['ai_transcripts', 'ai_actions', 'ai_answers', 'ai_conversations', 'ai_knowledge_chunks', 'ai_knowledge_sources', 'ai_usage', 'ai_settings'] as $table) {
            DB::statement("drop table if exists {$table}");
        }
    }
};
