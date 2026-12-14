<?php

declare(strict_types=1);

namespace Modules\Addresses\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\AddressReasons;
use Modules\Addresses\Domain\Governorate;

/** Normalise and score a pasted address (#109, #110). Stateless: nothing is stored. */
final class ParseController
{
    public function __invoke(Request $request, AddressNormaliser $normaliser): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:500'],
            'governorate' => ['sometimes', 'nullable', 'string', Rule::enum(Governorate::class)],
        ]);

        $check = $normaliser->parse((string) $data['text'], Governorate::tryFrom((string) ($data['governorate'] ?? '')))->toCheck();

        return response()->json(['data' => [...$check, 'reasons' => AddressReasons::explain($check['reasons'])]]);
    }
}
