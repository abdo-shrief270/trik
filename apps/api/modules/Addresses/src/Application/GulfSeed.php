<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Illuminate\Database\Connection;
use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Place;

/**
 * Copies the Gulf places (#296) into `addresses_districts` next to Egypt's (the region code goes in `governorate`),
 * for the trigram search. Upserts by (country, code) and deletes the codes of these countries no longer shipped; run
 * by the migration that ships a dataset version, on every database (owner).
 */
final class GulfSeed
{
    public static function sync(Connection $db): int
    {
        $gulf = new GulfPlaces;
        $rows = array_map(fn (Place $p): array => [
            'country' => $p->country,
            'code' => $p->code,
            'governorate' => $p->region,
            'kind' => $p->kind,
            'name_ar' => $p->nameAr,
            'name_en' => $p->nameEn,
            'aliases' => json_encode($p->aliases, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'search' => implode(' ', array_unique(array_map(
                fn (string $s): string => implode(' ', array_map(ArabicText::key(...), preg_split('/\s+/u', ArabicText::display($s)) ?: [])),
                [$p->nameAr, $p->nameEn, ...$p->aliases],
            ))),
            'data_version' => $gulf->version(Country::from($p->country)),
        ], $gulf->all());

        $db->transaction(function () use ($db, $rows, $gulf): void {
            foreach (array_chunk($rows, 200) as $chunk) {
                $db->table('addresses_districts')->upsert($chunk, ['country', 'code'], ['governorate', 'kind', 'name_ar', 'name_en', 'aliases', 'search', 'data_version']);
            }
            foreach (GulfPlaces::COUNTRIES as $country) {
                $db->table('addresses_districts')->where('country', $country->value)->where('data_version', '!=', $gulf->version($country))->delete();
            }
        });

        return count($rows);
    }
}
