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
 * one row per session, address, browser and quarter of an hour. Decided here from what the server saw, never from what the browser says of itself; a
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

        $view = $staff->userId() === null ? null : $this->view($request, $response, $staff);

        if ($staff->userId() !== null && ($view === null || ! rescue(fn (): bool => Cache::has($view), false))) {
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
            if ($view !== null) {
                rescue(fn () => Cache::put($view, 1, self::VIEW_SECONDS)); // once the row is there: never a view without one
            }
        }

        return $response;
    }

    /** The page of the machines that this session looks at, or null: always a row. Whatever the row says of who reads belongs to it. */
    private function view(Request $request, Response $response, StaffContext $staff): ?string
    {
        $route = $request->route();
        $name = is_object($route) ? (string) $route->getName() : '';
        if (! in_array($name, self::MACHINES, true) || $response->getStatusCode() !== 200 || $staff->tokenId() === null) {
            return null;
        }
        $reader = implode('|', [$request->ip(), $request->userAgent(), $request->header(PlatformAudit::ON_BEHALF_HEADER)]);

        return "platform-audit-view:{$staff->tokenId()}:{$name}:".hash('sha256', $reader);
    }
}
