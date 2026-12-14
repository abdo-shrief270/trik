<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Editing an order in chat (#111): after Change, the customer picks what to change (address, items, something else).
 *  - confirmation_settings.change_options: offer that menu (on by default) instead of handing every Change to a person.
 *  - confirmation_address_requests.trigger: 'change' (the customer chose to change the address).
 *  - runs waiting for the customer's answer to the menu are escalated by the minute tick (their own partial index).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table confirmation_settings add column if not exists change_options boolean not null default true');
        DB::statement('alter table confirmation_address_requests drop constraint if exists confirmation_address_requests_trigger_check');
        DB::statement("alter table confirmation_address_requests add constraint confirmation_address_requests_trigger_check check (trigger in ('confirmation', 'agent', 'change'))");
        DB::statement("create index if not exists confirmation_runs_awaiting_change on confirmation_runs (next_action_at) where status = 'awaiting_change'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists confirmation_runs_awaiting_change');
        DB::statement('alter table confirmation_address_requests drop constraint if exists confirmation_address_requests_trigger_check');
        DB::statement("alter table confirmation_address_requests add constraint confirmation_address_requests_trigger_check check (trigger in ('confirmation', 'agent'))");
        DB::statement('alter table confirmation_settings drop column if exists change_options');
    }
};
