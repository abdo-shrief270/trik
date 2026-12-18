<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Addresses\Application\Districts;
use Modules\Addresses\Application\GulfPlaces;
use Modules\Addresses\Application\RegionRule;
use Modules\Addresses\Domain\ArabicText;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Governorate;
use Modules\Selling\Domain\ShippingFee;
use Modules\Selling\Infrastructure\Models\ShippingRate;

/**
 * The shipping calculator (#122): the seller's delivery rates by governorate and district, by weight, with a free
 * delivery threshold and the expected days. The most precise active rate wins: the district's, then the governorate's,
 * then the rate for everywhere. A seller with no rate at all charges nothing (`quoted: false`); a seller with rates
 * that don't cover the address can't deliver there (422 `shipping-not-covered`).
 *
 * Gulf regions (#296, `gulf`): a rate's `governorate` may be a Gulf region code (`SA-01`, `KW-HA`…) and its `district`
 * one of that region's places (`SA-01.olaya`); an address in that region is quoted the same way.
 */
final class ShippingRates
{
    public const MAX_RATES = 500;

    public function __construct(private readonly Districts $districts, private readonly GulfPlaces $gulf) {}

    /** @return array<string, list<mixed>> */
    public static function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'governorate' => ['sometimes', 'nullable', 'string', 'max:8', new RegionRule('')],
            'district' => ['sometimes', 'nullable', 'string', 'max:32'],
            'name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'base_fee' => [$req, 'integer', 'min:0', 'max:100000000'],
            'included_grams' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'per_kg_fee' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'free_over' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'min_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'max_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): ShippingRate
    {
        if (ShippingRate::query()->count() >= self::MAX_RATES) {
            throw Problem::conflict('shipping-rate-limit', 'A workspace has at most '.self::MAX_RATES.' delivery rates.');
        }

        return $this->save(new ShippingRate, $data);
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data): ShippingRate
    {
        return $this->save(ShippingRate::query()->findOrFail($id), $data);
    }

    /**
     * The fee to deliver this weight to this place, for this subtotal (after discounts).
     *
     * @return array{quoted: bool, fee: int, rate_id: string|null, min_days: int|null, max_days: int|null, free: bool, weight_grams: int}
     *
     * @throws Problem 422 `shipping-not-covered`
     */
    public function quote(Governorate|string|null $region, ?string $area, int $weightGrams, int $subtotal): array
    {
        $rates = ShippingRate::query()->where('active', true)->get();
        if ($rates->isEmpty()) {
            return ['quoted' => false, 'fee' => 0, 'rate_id' => null, 'min_days' => null, 'max_days' => null, 'free' => false, 'weight_grams' => $weightGrams];
        }
        $region = $region instanceof Governorate ? $region->value : $region;
        $district = $this->district($region, $area);
        $pick = $rates->first(fn (ShippingRate $r): bool => $district !== null && $r->district === $district && $r->governorate === $region)
            ?? $rates->first(fn (ShippingRate $r): bool => $region !== null && $r->governorate === $region && $r->district === null)
            ?? $rates->first(fn (ShippingRate $r): bool => $r->governorate === null);
        if ($pick === null) {
            throw Problem::unprocessable('shipping-not-covered', 'There is no delivery rate for this place. Add one in Settings › Shipping, or fix the address.');
        }
        $fee = ShippingFee::of($pick->base_fee, $pick->included_grams, $pick->per_kg_fee, $pick->free_over, $weightGrams, $subtotal);

        return ['quoted' => true, 'fee' => $fee, 'rate_id' => $pick->id, 'min_days' => $pick->min_days, 'max_days' => $pick->max_days, 'free' => $fee === 0, 'weight_grams' => $weightGrams];
    }

    /**
     * The district code an address's area names, within its governorate (a code, or a name in Arabic or English); in a
     * Gulf region, the place code (#296).
     */
    public function district(Governorate|string|null $region, ?string $area): ?string
    {
        $region = $region instanceof Governorate ? $region->value : $region;
        if ($region === null || $area === null || trim($area) === '') {
            return null;
        }
        $country = Country::ofRegion($region);
        if ($country !== null && $country !== Country::Egypt) {
            $place = $this->gulf->place(trim($area));
            if ($place !== null) {
                return $place->region === $region ? $place->code : null;
            }
            foreach ($this->gulf->placesByKey($country, ArabicText::phraseKey($area)) as $p) {
                if ($p->region === $region) {
                    return $p->code;
                }
            }

            return null;
        }
        $governorate = Governorate::tryFrom($region);
        if ($governorate === null) {
            return null;
        }
        $byCode = $this->districts->byCode(trim($area));
        if ($byCode !== null) {
            return $byCode->governorate === $governorate ? $byCode->code : null;
        }
        foreach ($this->districts->byKey(ArabicText::phraseKey($area)) as $d) {
            if ($d->governorate === $governorate) {
                return $d->code;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function present(ShippingRate $r): array
    {
        return [
            'id' => $r->id, 'governorate' => $r->governorate, 'district' => $r->district, 'name' => $r->name, 'base_fee' => $r->base_fee,
            'included_grams' => $r->included_grams, 'per_kg_fee' => $r->per_kg_fee, 'free_over' => $r->free_over,
            'min_days' => $r->min_days, 'max_days' => $r->max_days, 'active' => $r->active,
            'created_at' => $r->created_at->toIso8601String(), 'updated_at' => $r->updated_at->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $data */
    private function save(ShippingRate $rate, array $data): ShippingRate
    {
        $rate->fill(array_intersect_key($data, array_flip(['governorate', 'district', 'name', 'base_fee', 'included_grams', 'per_kg_fee', 'free_over', 'min_days', 'max_days', 'active'])));
        if ($rate->district !== null) {
            $region = $this->districts->byCode($rate->district)?->governorate->value ?? $this->gulf->place($rate->district)?->region;
            if ($region === null || $rate->governorate === null || $region !== $rate->governorate) {
                throw Problem::invalid(['district' => ['Choose a district of the rate\'s governorate (GET /v1/addresses/districts).']]);
            }
        }
        if (($rate->max_days ?? 3) < ($rate->min_days ?? 1)) {
            throw Problem::invalid(['max_days' => ['The latest day can\'t be before the earliest.']]);
        }
        try {
            DB::transaction(fn () => $rate->save());
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('shipping-rate-exists', 'There is already a rate for this place: change that one.');
        }

        return $rate;
    }
}
