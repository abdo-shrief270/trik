<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suspension of a user by Trik staff (#423): their sessions and tokens are revoked, and sign-in is refused with
 * `account-suspended` (staff sign-in too). Reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('suspended_at')->nullable();
            $table->string('suspended_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['suspended_at', 'suspended_reason']));
    }
};
