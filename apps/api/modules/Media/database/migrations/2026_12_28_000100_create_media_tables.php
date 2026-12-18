<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Media (#94, #65): one row per stored file (WhatsApp media both ways, deposit proofs), private on the media disk and
 * served only through signed URLs once scanned; and a usage counter per workspace, moved by every store and delete in
 * the same transaction. New, empty tables: safe while the previous release serves.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table media_files (
                id uuid primary key,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                kind varchar(16) not null check (kind in ('image', 'video', 'audio', 'document', 'sticker')),
                purpose varchar(24) not null check (purpose in ('message', 'deposit_proof')),
                source varchar(16) not null check (source in ('upload', 'inbound')),
                status varchar(16) not null check (status in ('pending', 'clean', 'infected', 'failed', 'deleted')),
                disk varchar(32) not null,
                path varchar(255) not null,
                mime varchar(128) not null,
                size bigint not null check (size >= 0),
                sha256 char(64) not null,
                filename varchar(160) not null,
                uploaded_by uuid,
                message_id uuid,
                attached_at timestamptz,
                scanner varchar(16),
                scanned_at timestamptz,
                scan_signature varchar(200),
                converted_from varchar(64),
                provider_ids jsonb not null default '{}',
                expires_at timestamptz,
                deleted_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            )
            SQL);
        DB::statement('create index media_files_workspace on media_files (workspace_id, created_at desc)');
        // the retention sweep (media:prune) reads only rows due, across workspaces
        DB::statement("create index media_files_expiry on media_files (expires_at) where status <> 'deleted' and expires_at is not null");
        // an upload sent twice (a retried request) finds its first copy
        DB::statement("create index media_files_dedupe on media_files (workspace_id, uploaded_by, sha256) where attached_at is null and status <> 'deleted'");
        RowLevelSecurity::enable('media_files');

        DB::statement(<<<'SQL'
            create table media_usage (
                workspace_id uuid primary key references workspaces (id) on delete cascade,
                files bigint not null default 0,
                bytes bigint not null default 0,
                updated_at timestamptz
            )
            SQL);
        RowLevelSecurity::enable('media_usage');
    }

    public function down(): void
    {
        Schema::dropIfExists('media_usage');
        Schema::dropIfExists('media_files');
    }
};
