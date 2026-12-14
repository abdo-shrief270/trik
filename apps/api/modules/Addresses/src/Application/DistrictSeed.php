<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Illuminate\Database\Connection;
use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\District;

/**
 * Copies the data file into `addresses_districts` (#90), for SQL joins and the trigram search. Upserts by code and
 * deletes codes no longer shipped; run by the migrations that ship a dataset version, on every database (owner).
 */
final class DistrictSeed
{
    public static function sync(Connection $db): int
    {
        $districts = new Districts;
        $version = $districts->version();
        $rows = array_map(fn (District $d): array => [
            'country' => $d->country,
            'code' => $d->code,
            'governorate' => $d->governorate->value,
            'kind' => $d->kind,
            'name_ar' => $d->nameAr,
            'name_en' => $d->nameEn,
            'aliases' => json_encode($d->aliases, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            // what the trigram search compares: every spelling, normalised the way the normaliser reads text
            'search' => implode(' ', array_unique(array_map(
                fn (string $s): string => implode(' ', array_map(ArabicText::key(...), preg_split('/\s+/u', ArabicText::display($s)) ?: [])),
                [$d->nameAr, $d->nameEn, ...$d->aliases],
            ))),
            'data_version' => $version,
        ], $districts->all());

        $db->transaction(function () use ($db, $rows, $version): void {
            foreach (array_chunk($rows, 200) as $chunk) {
                $db->table('addresses_districts')->upsert($chunk, ['country', 'code'], ['governorate', 'kind', 'name_ar', 'name_en', 'aliases', 'search', 'data_version']);
            }
            $db->table('addresses_districts')->where('country', Districts::COUNTRY)->where('data_version', '!=', $version)->delete();
        });

        return count($rows);
    }
}
