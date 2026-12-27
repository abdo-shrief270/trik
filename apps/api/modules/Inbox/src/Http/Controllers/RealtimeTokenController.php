<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Realtime\ConnectionToken;
use App\Support\Realtime\Live;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Inbox\Application\Channels;

/**
 * A real-time connection for the current workspace. The server picks the channels: the person's own channel
 * (badges in every workspace), and the workspace's inbox channel (conversations, orders, confirmations) only for
 * someone who can see conversations or orders there. The client reconnects with a new token when it switches
 * workspace, and before each token expires.
 */
final class RealtimeTokenController
{
    public function __invoke(Request $request, TenantContext $context): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $workspace = $context->require();
        $channels = [Channels::user($userId), Live::EVERYONE, Live::channel($workspace)];

        if (Gate::allows('inbox.conversations.view') || Gate::allows('orders.orders.view')) {
            $channels[] = Channels::inbox($workspace);
        }
        // the parts of the workspace this person's role can see (config/live.php)
        foreach ((array) config('live.areas') as $area => $permissions) {
            if ($permissions !== null && Gate::any($permissions)) {
                $channels[] = Live::channel($workspace, (string) $area);
            }
        }

        $token = ConnectionToken::issue($userId, $channels);

        return response()->json(['data' => [...$token, 'channels' => $channels]])->header('Cache-Control', 'no-store');
    }
}
