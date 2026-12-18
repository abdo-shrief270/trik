<?php

declare(strict_types=1);

namespace Modules\Addresses\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Addresses\Application\Places;
use Modules\Addresses\Domain\Country;
use Modules\Addresses\Domain\Region;

/** The countries Trik has local data for (#296), and each one's first-level regions. Reference data. */
final class CountryController
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (Country $c): array => $c->toArray(), Country::cases())]);
    }

    public function regions(Request $request, Places $places): JsonResponse
    {
        $data = $request->validate(['country' => ['required', 'string', Rule::enum(Country::class)]]);
        $country = Country::from($data['country']);

        return response()->json([
            'data' => array_map(fn (Region $r): array => $r->toArray(), $places->regions($country)),
            'meta' => ['country' => $country->value],
        ]);
    }
}
