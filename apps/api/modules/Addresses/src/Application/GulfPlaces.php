<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Place;
use Modules\Addresses\Domain\Region;

/**
 * Gulf regions and places (#296): Saudi Arabia, the UAE, Kuwait, Qatar, Bahrain and Oman, from data/<country>.php, kept in memory once per process
 * (immutable: Octane-safe). Egypt keeps its own richer dataset (Districts, the normaliser); this is the picker's data
 * for the Gulf, and what branches and settings validate region and district codes against.
 */
final class GulfPlaces
{
    /** @var list<Country> */
    public const array COUNTRIES = [Country::SaudiArabia, Country::Uae, Country::Kuwait, Country::Qatar, Country::Bahrain, Country::Oman];

    /** @var array<string, array{version: string, regions: list<Region>, places: list<Place>, byCode: array<string, Place>, regionCodes: array<string, Region>, regionKeys: array<string, Region>, placeKeys: array<string, list<Place>>, fuzzy: array<string, string>}>|null */
    private static ?array $index = null;

    public function version(Country $country): string
    {
        return self::index()[$country->value]['version'] ?? '';
    }

    /** @return list<Region> */
    public function regions(Country $country): array
    {
        return self::index()[$country->value]['regions'] ?? [];
    }

    /** @return list<Place> sorted by Arabic name */
    public function places(Country $country, ?string $region = null): array
    {
        $places = array_values(array_filter(self::index()[$country->value]['places'] ?? [], fn (Place $p): bool => $region === null || $p->region === $region));
        usort($places, fn (Place $a, Place $b): int => strcmp($a->nameAr, $b->nameAr));

        return $places;
    }

    /** @return list<Place> every place of every Gulf country, dataset order (the seed) */
    public function all(): array
    {
        $all = [];
        foreach (self::index() as $country) {
            array_push($all, ...$country['places']);
        }

        return $all;
    }

    public function region(string $code): ?Region
    {
        foreach (self::index() as $country) {
            if (isset($country['regionCodes'][$code])) {
                return $country['regionCodes'][$code];
            }
        }

        return null;
    }

    public function place(string $code): ?Place
    {
        foreach (self::index() as $country) {
            if (isset($country['byCode'][$code])) {
                return $country['byCode'][$code];
            }
        }

        return null;
    }

    public static function isGulf(?Country $country): bool
    {
        return $country !== null && in_array($country, self::COUNTRIES, true);
    }

    /** A region of this country a phrase key names (its Arabic or English name or a spelling: ArabicText::phraseKey). */
    public function regionByKey(Country $country, string $key): ?Region
    {
        return self::index()[$country->value]['regionKeys'][$key] ?? null;
    }

    /** @return list<Place> the places of this country a phrase key names, dataset order */
    public function placesByKey(Country $country, string $key): array
    {
        return self::index()[$country->value]['placeKeys'][$key] ?? [];
    }

    public function isPlaceKey(Country $country, string $key): bool
    {
        $i = self::index()[$country->value] ?? null;

        return $i !== null && (isset($i['placeKeys'][$key]) || isset($i['regionKeys'][$key]));
    }

    /**
     * A misspelt region or place name of this country (the same edit-distance rule as Districts::closest: 1, or 2 for
     * names of 9 letters or more; null when two candidates tie or nothing is that close).
     */
    public function closest(Country $country, string $key, ?string $withinRegion = null): Place|Region|null
    {
        $len = mb_strlen($key);
        $i = self::index()[$country->value] ?? null;
        if ($len < 4 || $i === null) {
            return null;
        }
        $limit = $len >= 9 ? 2 : 1;
        $ascii = ArabicText::ascii($key);
        $best = null;
        $bestDistance = PHP_INT_MAX;
        $tie = false;
        foreach ($i['fuzzy'] as $candidate => $original) {
            if (abs(strlen($candidate) - strlen($ascii)) > $limit) {
                continue;
            }
            $d = levenshtein($ascii, $candidate);
            if ($d > $limit || $d > $bestDistance) {
                continue;
            }
            $target = $i['regionKeys'][$original] ?? null;
            if ($target === null) {
                $places = array_values(array_filter($i['placeKeys'][$original] ?? [], fn (Place $p): bool => $withinRegion === null || $p->region === $withinRegion));
                $target = $places[0] ?? null;
            }
            if ($target === null) {
                continue;
            }
            $tie = $d === $bestDistance && $best !== $target;
            if ($d < $bestDistance) {
                $tie = false;
            }
            $best = $target;
            $bestDistance = $d;
        }

        return $tie || $bestDistance === 0 ? null : $best;
    }

    /** @return array<string, array{version: string, regions: list<Region>, places: list<Place>, byCode: array<string, Place>, regionCodes: array<string, Region>, regionKeys: array<string, Region>, placeKeys: array<string, list<Place>>, fuzzy: array<string, string>}> */
    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $index = [];
        foreach (self::COUNTRIES as $country) {
            /** @var array{country: string, version: string, regions: list<array{0: string, 1: string, 2: string, 3: list<string>}>, districts: list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: list<string>}>} $data */
            $data = require dirname(__DIR__, 2).'/data/'.strtolower($country->value).'.php';
            $regions = $regionCodes = $places = $byCode = $regionKeys = $placeKeys = $fuzzy = [];
            foreach ($data['regions'] as [$code, $ar, $en, $aliases]) {
                $regions[] = $regionCodes[$code] = $region = new Region($country->value, $code, $ar, $en, $aliases);
                foreach (array_unique(array_filter(array_map(ArabicText::phraseKey(...), [$ar, $en, ...$aliases]))) as $key) {
                    $regionKeys[$key] ??= $region;
                    $fuzzy[ArabicText::ascii($key)] = $key;
                }
            }
            foreach ($data['districts'] as [$region, $slug, $kind, $ar, $en, $aliases]) {
                $code = $region.'.'.$slug;
                $places[] = $byCode[$code] = $place = new Place($country->value, $code, $region, $kind, $ar, $en, $aliases);
                foreach (array_unique(array_filter(array_map(ArabicText::phraseKey(...), [$ar, $en, ...$aliases]))) as $key) {
                    $placeKeys[$key][] = $place;
                    $fuzzy[ArabicText::ascii($key)] ??= $key;
                }
            }
            $index[$country->value] = [
                'version' => $data['version'], 'regions' => $regions, 'places' => $places, 'byCode' => $byCode, 'regionCodes' => $regionCodes,
                'regionKeys' => $regionKeys, 'placeKeys' => $placeKeys, 'fuzzy' => $fuzzy,
            ];
        }

        return self::$index = $index;
    }
}
