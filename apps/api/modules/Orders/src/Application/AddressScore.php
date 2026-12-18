<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Routing\BranchRouter;
use Modules\Addresses\Application\AddressCountries;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\NormalisedAddress;

/**
 * The address confidence columns of an order (#110), from the normaliser (#109), in memory, and its branch (#291): one
 * small query when the `branches` feature is on.
 */
final class AddressScore
{
    public function __construct(private readonly AddressNormaliser $normaliser, private readonly BranchRouter $branches, private readonly AddressCountries $countries) {}

    /**
     * The columns for an address; a customer's Gulf phone reads an address that names no country with that country's
     * regions (#296, AddressCountries).
     *
     * @return array<string, mixed>
     */
    public function columns(Address $address, bool $hasPhone = true, ?string $phone = null): array
    {
        $address = $this->countries->localise($address, $phone);

        return $this->withBranch(self::of($this->normaliser->normalise($address, $hasPhone)), $address);
    }

    /** The address in the customer's country when it names none and their phone is a Gulf one (#296). */
    public function localise(Address $address, ?string $phone): Address
    {
        return $this->countries->localise($address, $phone);
    }

    /**
     * The branch that serves the address (#291), added as `branch_id` when one does (a district the normaliser
     * matched wins over the governorate). Nothing is added when no branch covers it, so an order keeps its branch.
     *
     * @param  array{address_confidence: int, address_check: array<string, mixed>}  $columns
     * @return array<string, mixed>
     */
    public function withBranch(array $columns, Address $address): array
    {
        $check = $columns['address_check'];
        $district = is_array($check['district'] ?? null) && is_string($check['district']['code'] ?? null) ? $check['district']['code'] : null;
        $suggested = is_array($check['suggestion'] ?? null) && is_string($check['suggestion']['governorate'] ?? null) ? $check['suggestion']['governorate'] : null;
        $branch = $this->branches->forAddress($address->regionCode() ?? $suggested, $district);

        return $branch === null ? $columns : [...$columns, 'branch_id' => $branch];
    }

    /** @return array{address_confidence: int, address_check: array<string, mixed>} */
    public static function of(NormalisedAddress $read): array
    {
        return ['address_confidence' => $read->confidence->score, 'address_check' => $read->toCheck(AddressNormaliser::lowBelow())];
    }
}
