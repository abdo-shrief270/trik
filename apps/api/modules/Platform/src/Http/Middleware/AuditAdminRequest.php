<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every admin request, reads included (ADR 0013 §7: one row per screen view), after `platform` identified the staff member.
 * Actions that change something also record their own event with before/after data inside their transaction.
 *
 * An open screen reads the state of the machines (MACHINES) again by itself, every 15 seconds on Health. That is one view, not 240 an hour:
 * one row per session, address and quarter of an hour. Decided here from what the server saw, never from what the browser says of itself; a
 * refusal and any other page are always a row, and so is everything while the cache is away.
 */
final class AuditAdminRequest
{
    /** Routes that answer with queues, disks, tasks and releases: no customer, and nothing of one shop but its number's quality. */
    private const array MACHINES = ['platform.health', 'platform.operations'];

    private const int VIEW_SECONDS = 900;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $staff = app(StaffContext::class);

        if ($staff->userId() !== null && ! $this->sameView($request, $response, $staff)) {
            $route = $request->route();
            app(PlatformAudit::class)->record(
                'request',
                (string) $staff->email(),
                data: [
                    'route' => is_object($route) ? $route->getName() : null,
                    'status' => $response->getStatusCode(),
                    'query' => array_intersect_key($request->query(), array_flip(['q', 'cursor', 'action', 'staff_user_id', 'workspace_id', 'target_type', 'target_id'])),
                ],
            );
        }

        return $response;
    }

    /** This session read the same page of the machines moments ago, and that is a row already. */
    private function sameView(Request $request, Response $response, StaffContext $staff): bool
    {
        $route = $request->route();
        $name = is_object($route) ? (string) $route->getName() : '';
        if (! in_array($name, self::MACHINES, true) || $response->getStatusCode() !== 200 || $staff->tokenId() === null) {
            return false;
        }

        return (bool) rescue(fn (): bool => ! Cache::add("platform-audit-view:{$staff->tokenId()}:{$name}:{$request->ip()}", 1, self::VIEW_SECONDS), false);
    }
}
