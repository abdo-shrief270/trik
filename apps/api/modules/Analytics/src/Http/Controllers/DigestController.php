<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Analytics\Application\Digest;

/** The daily digest (#226): my choice in this workspace, and the signed unsubscribe from the email. */
final class DigestController
{
    public function show(Request $request, Digest $digest, TenantContext $tenant): JsonResponse
    {
        return response()->json(['data' => $digest->preference($tenant->require(), (string) $request->user()?->getAuthIdentifier())]);
    }

    public function update(Request $request, Digest $digest, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate(['enabled' => ['required', 'boolean']]);

        return response()->json(['data' => $digest->set($tenant->require(), (string) $request->user()?->getAuthIdentifier(), (bool) $in['enabled'])]);
    }

    /**
     * No sign-in: the signature (checked by the `signed:relative` middleware) proves the link came from Trik's email for
     * that member and workspace. Turns that member's digest off there; nothing else.
     */
    public function unsubscribe(Request $request, Digest $digest, TenantContext $tenant): JsonResponse
    {
        $user = (string) $request->query('u', '');
        $workspace = (string) $request->query('w', '');
        if (! Str::isUuid($user) || ! Str::isUuid($workspace)) {
            throw Problem::forbidden('invalid-signature', 'This link is not valid.');
        }
        if (Catalog::table('workspaces')->where('id', $workspace)->doesntExist()) {
            return response()->json(['data' => ['enabled' => false]]);
        }
        $tenant->run($workspace, fn () => $digest->set($workspace, $user, false));

        return response()->json(['data' => ['enabled' => false]]);
    }
}
