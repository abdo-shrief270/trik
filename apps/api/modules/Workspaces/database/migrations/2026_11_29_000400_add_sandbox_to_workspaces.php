<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lab workspaces (ADR 0014): real workspaces the System Lab sends synthetic webhooks to. Flagged so they are fenced
 * from the outside world (lab numbers and stores never call a provider) and left out of every metric.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->boolean('sandbox')->default(false);
            $table->index('sandbox');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('sandbox'));
    }
};
