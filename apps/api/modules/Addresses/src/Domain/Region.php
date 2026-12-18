<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/** A first-level region of a country (#296): an Egyptian governorate, a Saudi region, an Emirate. */
final readonly class Region
{
    /** @param list<string> $aliases */
    public function __construct(
        public string $country,
        public string $code,
        public string $nameAr,
        public string $nameEn,
        public array $aliases = [],
    ) {}

    /** @return array{code: string, country: string, name_ar: string, name_en: string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'country' => $this->country, 'name_ar' => $this->nameAr, 'name_en' => $this->nameEn];
    }
}
