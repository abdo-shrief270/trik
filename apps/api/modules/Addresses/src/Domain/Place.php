<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/** A city, district or area of a Gulf region (#296), keyed "<region>.<slug>" ("SA-01.olaya"). */
final readonly class Place
{
    /** @param list<string> $aliases */
    public function __construct(
        public string $country,
        public string $code,
        public string $region,
        public string $kind,
        public string $nameAr,
        public string $nameEn,
        public array $aliases = [],
    ) {}

    /** @return array{code: string, country: string, region: string, kind: string, name_ar: string, name_en: string, aliases: list<string>} */
    public function toArray(): array
    {
        return [
            'code' => $this->code, 'country' => $this->country, 'region' => $this->region, 'kind' => $this->kind,
            'name_ar' => $this->nameAr, 'name_en' => $this->nameEn, 'aliases' => $this->aliases,
        ];
    }
}
