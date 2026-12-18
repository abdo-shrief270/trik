<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Channels\Application\IdentityLinks;

/** A Messenger, Instagram or website chat person, and linking them to a customer (never automatic). */
final class IdentityController
{
    public function show(string $identity, IdentityLinks $links): JsonResponse
    {
        return response()->json(['data' => $links->show($identity)]);
    }

    public function link(Request $request, string $identity, IdentityLinks $links): JsonResponse
    {
        $data = $request->validate(['contact_id' => ['required', 'uuid']]);

        return response()->json(['data' => $links->link($identity, $data['contact_id'], AccountController::userId($request))]);
    }

    public function unlink(Request $request, string $identity, IdentityLinks $links): JsonResponse
    {
        return response()->json(['data' => $links->unlink($identity, AccountController::userId($request))]);
    }
}
