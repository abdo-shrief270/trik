<?php

declare(strict_types=1);

namespace Modules\Confirmation\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Confirmation\Application\SetupPerson;
use Modules\Confirmation\Application\SetupSteps;

/**
 * The setup checklist of the seller's home page. For every member, with an unconfirmed email too: a step says itself when this
 * person may not see it (`no_access`) or must confirm their email first (`needs_email`).
 */
final class SetupController
{
    public function __invoke(Request $request, SetupSteps $steps): JsonResponse
    {
        $user = $request->user();
        $date = static fn (string $column): ?string => ($at = $user?->getAttribute($column)) === null ? null : Carbon::parse($at)->toIso8601String();

        return response()->json(['data' => $steps->forMember(
            new SetupPerson($date('email_verified_at'), $date('two_factor_confirmed_at')),
            static fn (string $permission): bool => $user?->can($permission) === true,
        )])->header('Cache-Control', 'private, no-cache');
    }
}
