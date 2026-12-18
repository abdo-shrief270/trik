<?php

declare(strict_types=1);

namespace Modules\Addresses\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\AddressReasons;
use Modules\Addresses\Application\AddressRules;
use Modules\Addresses\Application\RegionRule;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Governorate;

/**
 * Normalise and score a pasted address (#109, #110). Stateless: nothing is stored. With a Gulf `country` (#296, `gulf`)
 * the text is read with that country's regions and places; `governorate` is then one of its region codes.
 */
final class ParseController
{
    public function __invoke(Request $request, AddressNormaliser $normaliser): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:500'],
            'country' => ['sometimes', 'nullable', 'string', Rule::enum(Country::class), AddressRules::countryAllowed()],
            'governorate' => ['sometimes', 'nullable', 'string', 'max:8', new RegionRule('')],
        ]);
        $governorate = is_string($data['governorate'] ?? null) ? $data['governorate'] : null;
        $country = Country::tryFrom((string) ($data['country'] ?? '')) ?? ($governorate === null ? null : Country::ofRegion($governorate));

        $check = $normaliser->parse((string) $data['text'], Governorate::tryFrom((string) $governorate), false, $country, $governorate)->toCheck();

        return response()->json(['data' => [...$check, 'reasons' => AddressReasons::explain($check['reasons'])]]);
    }
}
