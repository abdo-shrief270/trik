<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\ConnectionToken;
use App\Support\Realtime\Live;
use App\Support\Realtime\LiveChannels;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Inbox\Application\Channels;

/**
 * A real-time connection for the current workspace. The server picks the channels: the person's own (badges in every
 * workspace), the one everybody is on (announcements), and what their role opens here (LiveChannels). The client asks for a
 * new token when it switches workspace or its role changes, and before each token expires.
 */
final class RealtimeTokenController
{
    public function __invoke(Request $request, TenantContext $context, PermissionGate $gate): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $channels = [Channels::user($userId), Live::EVERYONE, ...LiveChannels::of($context->require(), $gate->current($request->user()))];

        $token = ConnectionToken::issue($userId, $channels);

        return response()->json(['data' => [...$token, 'channels' => $channels]])->header('Cache-Control', 'no-store');
    }
}
