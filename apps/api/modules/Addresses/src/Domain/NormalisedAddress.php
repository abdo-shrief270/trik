<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/**
 * What the normaliser read in an address (#109): the structured address (raw text kept), the district it matched, where
 * the governorate came from, and the confidence (#110). A Gulf address (#296) has the place it matched (`place`, a
 * GulfPlaces city or area) instead of an Egyptian district. toCheck() is what orders store in `address_check`.
 */
final readonly class NormalisedAddress
{
    /**
     * @param  'structured'|'text'|'district'|null  $governorateSource
     * @param  array{latitude: float, longitude: float, name: string|null, address: string|null}|null  $location
     */
    public function __construct(
        public Address $address,
        public ?District $district,
        public ?string $governorateSource,
        public AddressConfidence $confidence,
        public string $version,
        public ?array $location = null,
        public ?Place $place = null,
    ) {}

    /** A courier has enough: governorate, area and street, and we are confident in it. */
    public function isGood(int $threshold = AddressConfidence::LOW): bool
    {
        return $this->address->isDeliverable() && ! $this->confidence->isLow($threshold);
    }

    /**
     * What the API shows and orders store (reason texts are added by the presenter).
     *
     * @return array{confidence: int, low: bool, low_below: int, reasons: list<array{code: string, points: int}>, governorate_source: string|null, district: array<string, mixed>|null, suggestion: array<string, string|null>, location: array<string, mixed>|null, version: string}
     */
    public function toCheck(int $threshold = AddressConfidence::LOW): array
    {
        return [
            'confidence' => $this->confidence->score,
            'low' => $this->confidence->isLow($threshold),
            'low_below' => $threshold,
            'reasons' => $this->confidence->reasons,
            'governorate_source' => $this->governorateSource,
            'district' => $this->district?->toArray() ?? $this->place?->toArray(),
            'suggestion' => $this->address->toArray(),
            'location' => $this->location,
            'version' => $this->version,
        ];
    }
}
