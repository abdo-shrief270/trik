<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every admin request, reads included (ADR 0013 §7), after `platform` identified the staff member. Actions
 * that change something also record their own event with before/after data inside their transaction.
 */
final class AuditAdminRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $staff = app(StaffContext::class);

        if ($staff->userId() !== null) {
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
}
