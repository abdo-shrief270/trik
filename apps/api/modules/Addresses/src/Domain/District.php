<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/** A district, city or area of a governorate (#90): reference data, the same for every workspace. */
final readonly class District
{
    /** @param list<string> $aliases */
    public function __construct(
        public string $country,
        public string $code,
        public Governorate $governorate,
        public string $kind,
        public string $nameAr,
        public string $nameEn,
        public array $aliases = [],
    ) {}

    /** @return array{code: string, country: string, governorate: string, kind: string, name_ar: string, name_en: string, aliases: list<string>} */
    public function toArray(): array
    {
        return [
            'code' => $this->code, 'country' => $this->country, 'governorate' => $this->governorate->value, 'kind' => $this->kind,
            'name_ar' => $this->nameAr, 'name_en' => $this->nameEn, 'aliases' => $this->aliases,
        ];
    }
}
