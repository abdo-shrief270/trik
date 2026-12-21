<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Governorate;
use Modules\Addresses\Domain\NormalisedAddress;

/**
 * Reads an address a customer wrote in chat (#108 confirmation, #196 delivery rescue): with Egypt's governorates and
 * districts, or (#296) with their country's regions and places when the order's address is in a Gulf country, the
 * store is in one, or the customer's Gulf phone and their reply both point there (AddressCountries, `gulf`). When the customer names no region, the one
 * the store gave is a fair guess.
 */
final class CustomerAddressReader
{
    public function __construct(private readonly AddressNormaliser $normaliser, private readonly AddressCountries $countries) {}

    /**
     * @param  array<string, mixed>  $stored  the order's address as stored
     * @param  array{latitude: float, longitude: float, name: string|null, address: string|null}|null  $location
     */
    public function read(string $text, array $stored, ?string $phone, ?array $location = null): NormalisedAddress
    {
        $raw = $text === '' ? null : $text;
        $order = Address::fromArray($stored);
        // the store's country, unless the order names one or the reply names a place in the customer's phone country (#590)
        $country = $this->countries->countryFor($order->hasCountry() ? $order : new Address(raw: $raw ?? $order->raw), $phone);

        if ($country !== Country::Egypt) {
            $read = $this->normaliser->normalise(new Address(raw: $raw, country: $country->value), true, $location);
            $known = $order->countryCode() === $country->value ? $order->region : null;
            if ($read->address->region === null && $known !== null) {
                $read = $this->normaliser->normalise(new Address(raw: $raw, country: $country->value, region: $known), true, $location);
            }

            return $read;
        }

        $read = $this->normaliser->normalise(new Address(raw: $raw), true, $location);
        $known = Governorate::tryFrom((string) ($stored['governorate'] ?? ''));
        if ($read->address->governorate === null && $known !== null) {
            $read = $this->normaliser->normalise(new Address(raw: $raw, governorate: $known), true, $location);
        }

        return $read;
    }
}
