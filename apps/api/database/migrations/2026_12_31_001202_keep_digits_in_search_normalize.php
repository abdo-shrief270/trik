<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * trik_search_normalize kept no Arabic-Indic digit (#69 review): its "diacritics" range U+064B–U+0670 also covers
 * U+0660–U+0669 (٠–٩) and U+066A–U+066F, so "٠١٢" became "" before the digits could be folded to 0–9, and a message or
 * name written with Arabic-Indic digits never matched. The range is now U+064B–U+065F plus U+0670 (superscript alef) and
 * the tatweel; the digits fold to ASCII as the function always meant to.
 *
 * Only the function changes here (a catalog update, no table lock). The trigram indexes built on it still hold the old
 * values: 2026_12_31_001203 rebuilds them concurrently, in its own migration. Until then a search may miss rows whose
 * text had Arabic-Indic digits (as before this change). The previous release calls the same function.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function trik_search_normalize(p text) returns text
            language sql immutable strict parallel safe
            as $$
                select pg_catalog.translate(
                    pg_catalog.regexp_replace(pg_catalog.lower(pg_catalog.normalize(p, 'NFKC')), '[\u064B-\u065F\u0670\u0640]', '', 'g'),
                    'أإآٱىة٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹',
                    'اااايه01234567890123456789'
                )
            $$
            SQL);
    }

    public function down(): void
    {
        // the function as 2026_12_19_000100 made it (digits dropped)
        DB::statement(<<<'SQL'
            create or replace function trik_search_normalize(p text) returns text
            language sql immutable strict parallel safe
            as $$
                select pg_catalog.translate(
                    pg_catalog.regexp_replace(pg_catalog.lower(pg_catalog.normalize(p, 'NFKC')), '[\u064B-\u0670\u0640]', '', 'g'),
                    'أإآٱىة٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹',
                    'اااايه01234567890123456789'
                )
            $$
            SQL);
    }
};
