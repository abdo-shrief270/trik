<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gulf localisation (#296) and the switcher's server fallback (#290):
 *  - workspaces.country (EG, SA, AE: the default calling code for typed phone numbers and the address data) and
 *    workspaces.calendar (gregorian or hijri: how the apps show dates; the API keeps ISO 8601). Constant defaults:
 *    adding them rewrites nothing; shard copies get them through ShardMirror.
 *  - users.calendar: a person's own choice (null = the workspace's), and users.last_workspace_id: the workspace they
 *    last opened, for a device that has none remembered (null when it is deleted).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table workspaces add column if not exists country char(2) not null default 'EG', add column if not exists calendar varchar(10) not null default 'gregorian'");
        DB::statement('alter table workspaces drop constraint if exists workspaces_calendar_check');
        DB::statement("alter table workspaces add constraint workspaces_calendar_check check (calendar in ('gregorian', 'hijri'))");
        DB::statement('alter table users add column if not exists calendar varchar(10), add column if not exists last_workspace_id uuid');
        DB::statement('alter table users drop constraint if exists users_calendar_check');
        DB::statement("alter table users add constraint users_calendar_check check (calendar in ('gregorian', 'hijri'))");
        $fk = DB::selectOne("select 1 as x from pg_constraint where conname = 'users_last_workspace_fk'");
        if ($fk === null) {
            DB::statement('alter table users add constraint users_last_workspace_fk foreign key (last_workspace_id) references workspaces (id) on delete set null');
        }
    }

    public function down(): void
    {
        DB::statement('alter table users drop constraint if exists users_last_workspace_fk');
        DB::statement('alter table users drop constraint if exists users_calendar_check');
        DB::statement('alter table users drop column if exists last_workspace_id, drop column if exists calendar');
        DB::statement('alter table workspaces drop constraint if exists workspaces_calendar_check');
        DB::statement('alter table workspaces drop column if exists calendar, drop column if exists country');
    }
};
