<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "feature:inbox": the route exists only where the feature is on for the workspace (#422). An override set by staff
 * in Trik HQ wins; System Lab (sandbox) workspaces have everything; otherwise config `trik.features.*` ('all', 'none',
 * or a comma-separated list of workspace ids). See App\Support\Features\Features. Runs after "workspace".
 */
final class EnsureFeatureEnabled
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! self::enabled($feature, $this->tenant->id())) {
            throw Problem::notFound();
        }

        return $next($request);
    }

    public static function enabled(string $feature, ?string $workspaceId): bool
    {
        return Features::enabled($feature, $workspaceId);
    }
}
