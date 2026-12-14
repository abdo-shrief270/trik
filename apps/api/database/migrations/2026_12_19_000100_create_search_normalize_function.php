<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Search text for the inbox search (#69), the same in every module that indexes text: NFKC, lower case, Arabic
 * diacritics and tatweel removed, أ إ آ ٱ → ا, ى → ي, ة → ه, Arabic-Indic and Persian digits → Western ones (the rules of
 * Contacts' StopWords). Immutable, so trigram indexes can be built on it. btree_gin lets one GIN index hold the workspace
 * and the text (both trusted extensions: the database owner may create them).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create extension if not exists pg_trgm');
        DB::statement('create extension if not exists btree_gin');
        DB::statement(<<<'SQL'
            create or replace function trik_search_normalize(p text) returns text
            language sql immutable strict parallel safe
            as $$
                select pg_catalog.translate(
                    pg_catalog.regexp_replace(pg_catalog.lower(pg_catalog.normalize(p, 'NFKC')), '[ً-ٰٟـ]', '', 'g'),
                    'أإآٱىة٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹',
                    'اااايه01234567890123456789'
                )
            $$
            SQL);
        // what a person typed, ready for `like '%…%'`: normalised, with the like wildcards escaped
        DB::statement(<<<'SQL'
            create or replace function trik_search_pattern(p text) returns text
            language sql immutable strict parallel safe
            as $$
                select '%' || pg_catalog.replace(pg_catalog.replace(pg_catalog.replace(public.trik_search_normalize(p), '\', '\\'), '%', '\%'), '_', '\_') || '%'
            $$
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists trik_search_pattern(text)');
        DB::statement('drop function if exists trik_search_normalize(text)');
    }
};
