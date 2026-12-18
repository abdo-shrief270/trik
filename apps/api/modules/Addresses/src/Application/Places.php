<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Governorate;
use Modules\Addresses\Domain\Region;

/**
 * Regions and districts of every country Trik has data for (#296), as one lookup for other modules: branches (#291)
 * validate their codes here. Egypt's governorates and districts (Governorate, Districts), and the Gulf's (GulfPlaces).
 */
final class Places
{
    public function __construct(private readonly Districts $districts, private readonly GulfPlaces $gulf) {}

    /** @return list<Region> */
    public function regions(Country $country): array
    {
        if ($country === Country::Egypt) {
            return array_map(fn (Governorate $g): Region => new Region('EG', $g->value, $g->nameAr(), $g->nameEn()), Governorate::cases());
        }

        return $this->gulf->regions($country);
    }

    public function isRegion(string $code): bool
    {
        return Governorate::tryFrom($code) !== null || $this->gulf->region($code) !== null;
    }

    public function isDistrict(string $code): bool
    {
        return $this->districts->byCode($code) !== null || $this->gulf->place($code) !== null;
    }

    /** A region's name (Arabic, or English), any country; null for an unknown or missing code. */
    public static function nameOf(?string $code, string $language = 'ar'): ?string
    {
        if ($code === null) {
            return null;
        }
        $g = Governorate::tryFrom($code);
        $r = $g === null ? (new GulfPlaces)->region($code) : null;

        return $language === 'ar' ? ($g?->nameAr() ?? $r?->nameAr) : ($g?->nameEn() ?? $r?->nameEn);
    }

    /** The country of a known region code (an Egyptian governorate or a Gulf region), null for an unknown one. */
    public function countryOf(string $code): ?Country
    {
        return $this->isRegion($code) ? Country::ofRegion($code) : null;
    }

    /** The region a district belongs to, null for an unknown code. */
    public function regionOf(string $districtCode): ?string
    {
        return $this->districts->byCode($districtCode)?->governorate->value ?? $this->gulf->place($districtCode)?->region;
    }
}
