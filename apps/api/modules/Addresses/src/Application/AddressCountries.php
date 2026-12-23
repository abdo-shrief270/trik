<?php

declare(strict_types=1);

namespace Modules\Addresses\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\NormalisedAddress;

/**
 * Which country's regions an address is read with (#296). In order:
 *
 * 1. An address that names its country or a region keeps it.
 * 2. The store's country: the workspace's country (Settings → Localisation; a Gulf one only where the workspace has the
 *    `gulf` feature, else Egypt). An Egyptian store's order stays Egyptian whatever the customer's phone (#590
 *    follow-up: a Saudi number ordering from a Cairo shop is usually a visitor or an expatriate's relative).
 * 3. The customer's phone counts only when it is from another country Trik has data for (a Gulf one with `gulf` on, or
 *    Egypt) **and** the address text, read in that country, names a region there and reads with more confidence than
 *    in the store's country: the address says otherwise ("السالمية" from a Kuwaiti number at an Egyptian store is read
 *    in Kuwait; "12 شارع التحرير الدقي" stays Egyptian).
 */
final class AddressCountries
{
    public function __construct(private readonly TenantContext $tenant, private readonly AddressNormaliser $normaliser) {}

    /** The country an address of a customer with this phone (digits, wa_id form) is read in. */
    public function countryFor(Address $address, ?string $phone, ?string $workspaceId = null): Country
    {
        if ($address->hasCountry()) {
            return Country::tryFrom($address->countryCode()) ?? Country::Egypt;
        }
        $workspaceId ??= $this->tenant->id();
        if (! $this->gulfEnabled($workspaceId)) {
            return Country::Egypt; // without `gulf` every address is Egyptian, as before (no read of the workspace's country)
        }
        $home = $this->storeCountry($workspaceId);
        $phoneCountry = Country::ofPhone($phone);
        if ($phoneCountry === null || $phoneCountry === $home) {
            return $home;
        }

        // the address says otherwise only when read in the phone's country it names a region there, and reads better
        // than in the store's (Egypt's place names are many: "قطعة" alone fuzzily matches a Cairo district)
        $there = $this->read($address, $phoneCountry);
        if ($there === null || ! $this->namesRegion($there, $phoneCountry)) {
            return $home;
        }
        $here = $this->read($address, $home);

        return $here === null || ! $this->namesRegion($here, $home) || $there->confidence->score > $here->confidence->score ? $phoneCountry : $home;
    }

    /** The address with its country set when it is read in a Gulf country; an Egyptian one is returned as is. */
    public function localise(Address $address, ?string $phone, ?string $workspaceId = null): Address
    {
        $country = $this->countryFor($address, $phone, $workspaceId);

        return $country === Country::Egypt || $address->hasCountry() ? $address : $address->inCountry($country);
    }

    public function gulfEnabled(?string $workspaceId = null): bool
    {
        return Features::enabled('gulf', $workspaceId ?? $this->tenant->id());
    }

    /** The workspace's country when Trik reads addresses there (Egypt or a Gulf one; `gulf` is on); else Egypt. */
    private function storeCountry(?string $workspaceId): Country
    {
        // read once per workspace for the request or job (an order drain asks for every order)
        $country = $workspaceId === null ? null : Country::tryFrom(app(WorkspaceCountries::class)->of($workspaceId));

        return $country !== null && ($country === Country::Egypt || GulfPlaces::isGulf($country)) ? $country : Country::Egypt;
    }

    /** The address's free text read in $country; null without text. */
    private function read(Address $address, Country $country): ?NormalisedAddress
    {
        $text = implode(' , ', array_filter([$address->raw, $address->area, $address->street, $address->landmark], fn (?string $s): bool => $s !== null && trim($s) !== ''));
        if (trim($text) === '') {
            return null;
        }

        return $country === Country::Egypt ? $this->normaliser->parse($text) : $this->normaliser->parse($text, null, false, $country);
    }

    /** Did the read find a region of $country in the text (an Egyptian governorate for Egypt)? */
    private function namesRegion(NormalisedAddress $read, Country $country): bool
    {
        return $country === Country::Egypt ? $read->address->governorate !== null : $read->address->region !== null;
    }
}
