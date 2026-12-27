<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Realtime\ConnectionToken;
use App\Support\Realtime\Live;
use Illuminate\Http\JsonResponse;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Infrastructure\PlatformGate;

/**
 * A real-time connection for Trik HQ: one channel per area this role can see (config/live.php, `hq`), which only say that the area
 * changed. The same connection tokens as the seller app's, with another subject; the client asks again before each expires, so
 * somebody whose session ended or who is no longer staff drops off within ten minutes.
 */
final class HqRealtimeTokenController
{
    public function __invoke(StaffContext $staff): JsonResponse
    {
        $grants = $staff->role()?->grants() ?? [];
        $registry = PlatformGate::registry();
        $channels = [];
        foreach ((array) config('live.hq.areas') as $area => $permissions) {
            foreach ((array) $permissions as $permission) {
                if ($registry->allows($grants, $permission)) {
                    $channels[] = Live::staffChannel((string) $area);

                    break;
                }
            }
        }

        return response()->json(['data' => [...ConnectionToken::issue('staff:'.$staff->userId(), $channels), 'channels' => $channels]])->header('Cache-Control', 'no-store');
    }
}
