<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Place;
use Modules\Addresses\Domain\Region;

/**
 * Saudi and Emirati regions and places (#296), from data/sa.php and data/ae.php, kept in memory once per process
 * (immutable: Octane-safe). Egypt keeps its own richer dataset (Districts, the normaliser); this is the picker's data
 * for the Gulf, and what branches and settings validate region and district codes against.
 */
final class GulfPlaces
{
    /** @var list<Country> */
    public const array COUNTRIES = [Country::SaudiArabia, Country::Uae];

    /** @var array<string, array{version: string, regions: list<Region>, places: list<Place>, byCode: array<string, Place>, regionCodes: array<string, Region>}>|null */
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

    /** @return list<Place> every place of both countries, dataset order (the seed) */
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

    /** @return array<string, array{version: string, regions: list<Region>, places: list<Place>, byCode: array<string, Place>, regionCodes: array<string, Region>}> */
    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $index = [];
        foreach (self::COUNTRIES as $country) {
            /** @var array{country: string, version: string, regions: list<array{0: string, 1: string, 2: string, 3: list<string>}>, districts: list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: list<string>}>} $data */
            $data = require dirname(__DIR__, 2).'/data/'.strtolower($country->value).'.php';
            $regions = $regionCodes = $places = $byCode = [];
            foreach ($data['regions'] as [$code, $ar, $en, $aliases]) {
                $regions[] = $regionCodes[$code] = new Region($country->value, $code, $ar, $en, $aliases);
            }
            foreach ($data['districts'] as [$region, $slug, $kind, $ar, $en, $aliases]) {
                $code = $region.'.'.$slug;
                $places[] = $byCode[$code] = new Place($country->value, $code, $region, $kind, $ar, $en, $aliases);
            }
            $index[$country->value] = ['version' => $data['version'], 'regions' => $regions, 'places' => $places, 'byCode' => $byCode, 'regionCodes' => $regionCodes];
        }

        return self::$index = $index;
    }
}
