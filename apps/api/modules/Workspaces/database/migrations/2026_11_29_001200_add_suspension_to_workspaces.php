<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suspension by Trik staff (#423, ADR 0013 §5). A suspended workspace's routes answer 423 `workspace-suspended`, and
 * nothing is sent from it (replies, confirmations, broadcasts); incoming messages are still stored. Reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->timestampTz('suspended_at')->nullable();
            $table->string('suspended_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn(['suspended_at', 'suspended_reason']));
    }
};
