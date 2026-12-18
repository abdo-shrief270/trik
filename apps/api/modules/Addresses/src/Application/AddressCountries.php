<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Country;

/**
 * Which country's regions an address is read with (#296). An address that names its country or a region keeps it;
 * otherwise the customer's phone picks: a Saudi, Emirati, Kuwaiti, Qatari, Bahraini or Omani number reads the address
 * against that country's regions and places, where the workspace has the `gulf` feature. Anything else is Egyptian,
 * as before (an Egyptian number, another country, or the feature off).
 */
final class AddressCountries
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** The country an address of a customer with this phone (digits, wa_id form) is read in. */
    public function countryFor(Address $address, ?string $phone, ?string $workspaceId = null): Country
    {
        if ($address->hasCountry()) {
            return Country::tryFrom($address->countryCode()) ?? Country::Egypt;
        }
        $country = Country::ofPhone($phone);

        return GulfPlaces::isGulf($country) && $country !== null && $this->gulfEnabled($workspaceId) ? $country : Country::Egypt;
    }

    /** The address with its country set when the phone picks a Gulf country; an Egyptian one is returned as is. */
    public function localise(Address $address, ?string $phone, ?string $workspaceId = null): Address
    {
        $country = $this->countryFor($address, $phone, $workspaceId);

        return $country === Country::Egypt || $address->hasCountry() ? $address : $address->inCountry($country);
    }

    public function gulfEnabled(?string $workspaceId = null): bool
    {
        return Features::enabled('gulf', $workspaceId ?? $this->tenant->id());
    }
}
