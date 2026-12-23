<?php

declare(strict_types=1);

use App\Support\Tenancy\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What Meta's webhooks already say about the business's own posts (W16): the caption, the picture and the permalink, so
 * a comment can be read next to its post. Only the account's own posts, never a visitor's: nothing personal. A new
 * table: the release before never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local lock_timeout = '5s'"); // the foreign keys lock their tables briefly: never queue the live release behind them
        DB::statement(<<<'SQL'
            create table channels_posts (
                account_id uuid not null references channels_accounts (id) on delete cascade,
                post_id varchar(100) not null,
                workspace_id uuid not null references workspaces (id) on delete cascade,
                caption text,
                picture_url text,
                permalink_url text,
                posted_at timestamptz,
                created_at timestamptz not null,
                updated_at timestamptz not null,
                primary key (account_id, post_id)
            )
            SQL);
        DB::statement('create index channels_posts_workspace_idx on channels_posts (workspace_id)');
        RowLevelSecurity::enable('channels_posts');
    }

    public function down(): void
    {
        Schema::dropIfExists('channels_posts');
    }
};
