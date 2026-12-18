<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * #563 → #94: deposit proofs recorded with the `media` flag on are stored, scanned and counted by the Media module;
 * `proof_media_id` points at that file. Proofs stored before keep `proof_disk` and `proof_path` and are read from there.
 * A nullable column without a default: a catalogue change only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table payments_deposits add column if not exists proof_media_id uuid');
    }

    public function down(): void
    {
        DB::statement('alter table payments_deposits drop column if exists proof_media_id');
    }
};
