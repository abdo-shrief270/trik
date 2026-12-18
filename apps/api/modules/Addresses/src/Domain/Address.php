<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

use Modules\Addresses\Application\GulfPlaces;

/**
 * A delivery address in the structured form couriers need (#344). `raw` keeps the address as the
 * store or the customer wrote it; the structured fields are filled by an agent (or, later, #109).
 *
 * Country-aware since #296: `country` (EG by default) and `region`, the first-level region's code: an Egyptian
 * governorate (`C`, `GZ`: then `governorate` holds it as the enum too) or a Gulf region (`SA-01`, `AE-DU`, `KW-HA`,
 * `QA-DA`, `BH-13`, `OM-MA`: `governorate` stays null). A Gulf address is stored (toArray) with the region code under
 * both `region` and the older `governorate` key, so filters, indexes and reports on `address->>'governorate'` keep
 * working and a release that only knows Egypt reads it as "no governorate"; a stored address without `country` is
 * Egyptian, exactly as before.
 */
final readonly class Address
{
    public function __construct(
        public ?string $raw = null,
        public ?Governorate $governorate = null,
        public ?string $area = null,
        public ?string $street = null,
        public ?string $building = null,
        public ?string $floor = null,
        public ?string $apartment = null,
        public ?string $landmark = null,
        public ?string $country = null,
        public ?string $region = null,
    ) {}

    /**
     * From stored or requested fields. The region comes from `region` or (older rows, older clients) `governorate`; its
     * code says its country (`SA-01` is Saudi), which wins over a `country` sent with it. Unknown codes are dropped
     * (requests are validated first: AddressRules).
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): self
    {
        $s = fn (string $k): ?string => isset($data[$k]) && is_scalar($data[$k]) && trim((string) $data[$k]) !== '' ? trim((string) $data[$k]) : null;
        $code = $s('region') ?? $s('governorate');
        $regionCountry = $code === null ? null : Country::ofRegion($code);
        $country = $regionCountry ?? Country::tryFrom(strtoupper((string) $s('country')));

        return new self(
            $s('raw'), $regionCountry === Country::Egypt ? Governorate::tryFrom((string) $code) : null,
            $s('area'), $s('street'), $s('building'), $s('floor'), $s('apartment'), $s('landmark'),
            $country?->value, $regionCountry === null ? null : $code,
        );
    }

    /** Was a country given (or a region, which says its country)? Otherwise the address is read as Egyptian. */
    public function hasCountry(): bool
    {
        return $this->country !== null || $this->regionCode() !== null;
    }

    /** The same address in another country (no region: the old one belongs to the old country). */
    public function inCountry(Country $country): self
    {
        return new self($this->raw, null, $this->area, $this->street, $this->building, $this->floor, $this->apartment, $this->landmark, $country->value, null);
    }

    /** The address's country (EG when none was given). */
    public function countryCode(): string
    {
        return $this->country ?? ($this->region !== null ? Country::ofRegion($this->region)?->value : null) ?? Country::Egypt->value;
    }

    /** The first-level region's code, any country: an Egyptian governorate (`C`) or a Gulf region (`SA-01`). */
    public function regionCode(): ?string
    {
        return $this->governorate?->value ?? $this->region;
    }

    public function isEgyptian(): bool
    {
        return $this->countryCode() === Country::Egypt->value;
    }

    /** Enough for a courier: the region (governorate), area and street. */
    public function isDeliverable(): bool
    {
        return $this->regionCode() !== null && $this->area !== null && $this->street !== null;
    }

    /**
     * Stored and shown form. An Egyptian address keeps exactly its earlier keys (no `country`, `region`: absent means
     * EG); a Gulf one adds `country` and `region`, with the region code under `governorate` too.
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        $gulf = $this->isEgyptian() ? [] : ['country' => $this->countryCode(), 'region' => $this->regionCode()];

        return [
            'raw' => $this->raw,
            ...$gulf,
            'governorate' => $this->regionCode(),
            'area' => $this->area,
            'street' => $this->street,
            'building' => $this->building,
            'floor' => $this->floor,
            'apartment' => $this->apartment,
            'landmark' => $this->landmark,
        ];
    }

    /**
     * One line for people (Arabic), e.g. "12 شارع التحرير، الدقي، الجيزة — بجوار البنك"; a Gulf region by its Arabic
     * name (the reference data in memory, GulfPlaces: plain PHP).
     */
    public function line(?string $regionName = null): ?string
    {
        if ($this->regionCode() === null && $this->street === null) {
            return $this->raw;
        }

        $parts = array_filter([
            trim(implode(' ', array_filter([$this->building, $this->street]))),
            $this->area,
            $this->governorate?->nameAr() ?? $regionName ?? ($this->region === null ? null : ((new GulfPlaces)->region($this->region)->nameAr ?? $this->region)),
        ]);
        $line = implode('، ', $parts);

        return $this->landmark !== null ? "{$line} — {$this->landmark}" : $line;
    }
}
