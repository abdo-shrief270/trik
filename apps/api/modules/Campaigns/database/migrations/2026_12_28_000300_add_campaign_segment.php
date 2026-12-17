<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A campaign's audience can be a dynamic segment (#124): the consent-allowed contacts who are also in it. The segment
 * lives in the Contacts module (no foreign key across modules); a deleted segment keeps its definition, so a campaign
 * that names one keeps its audience. A nullable column without a default: nothing is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table campaigns_campaigns add column if not exists segment_id uuid');
    }

    public function down(): void
    {
        DB::statement('alter table campaigns_campaigns drop column if exists segment_id');
    }
};
