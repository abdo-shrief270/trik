<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Features\Features;
use App\Support\Routing\BranchRouter;
use App\Support\Tenancy\TenantContext;
use Modules\Addresses\Application\AddressCountries;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\NormalisedAddress;
use Modules\Orders\Infrastructure\Models\Order;

/**
 * The address confidence columns of an order (#110), from the normaliser (#109), in memory, and its branch (#291): one
 * small query when the `branches` feature is on.
 */
final class AddressScore
{
    /** The Team module's feature that routes orders to branches (#291). */
    private const string BRANCHES = 'branches';

    public function __construct(
        private readonly AddressNormaliser $normaliser,
        private readonly BranchRouter $branches,
        private readonly AddressCountries $countries,
        private readonly TenantContext $tenant,
    ) {}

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
     * The branch that serves the address (#291) as `branch_id` (a district the normaliser matched wins over the
     * governorate, then the workspace's fallback branch). With branch routing on, an address no branch serves and no
     * fallback catches clears it (`branch_id` null): an order whose address moved out of its branch's area never stays
     * with the old branch. With routing off nothing is added, so an order keeps the branch it had.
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
        if ($branch !== null) {
            return [...$columns, 'branch_id' => $branch];
        }

        return $this->routesBranches() ? [...$columns, 'branch_id' => null] : $columns;
    }

    /**
     * What the timeline entry of a change records about the order's branch (#291): `branch: {from, to}` when the change
     * moved it (routed, rerouted, or cleared), else nothing. Read before the order is saved.
     *
     * @return array<string, array{from: string|null, to: string|null}>
     */
    public static function branchChange(Order $order): array
    {
        if (! $order->isDirty('branch_id')) {
            return [];
        }
        $from = $order->getOriginal('branch_id');

        return ['branch' => ['from' => is_string($from) ? $from : null, 'to' => $order->branch_id]];
    }

    /** @return array{address_confidence: int, address_check: array<string, mixed>} */
    public static function of(NormalisedAddress $read): array
    {
        return ['address_confidence' => $read->confidence->score, 'address_check' => $read->toCheck(AddressNormaliser::lowBelow())];
    }

    private function routesBranches(): bool
    {
        $workspaceId = $this->tenant->id();

        return $workspaceId !== null && Features::enabled(self::BRANCHES, $workspaceId);
    }
}
