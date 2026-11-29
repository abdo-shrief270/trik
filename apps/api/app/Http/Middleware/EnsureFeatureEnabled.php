<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * "feature:inbox": the route exists only where the feature is rolled out (config trik.features).
 * Values: 'all', 'none', or a comma-separated list of workspace ids; sandbox (System Lab) workspaces always have it.
 * Runs after "workspace".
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
        $setting = trim((string) config("trik.features.{$feature}", 'none'));

        $on = match ($setting) {
            'all' => true,
            'none', '' => false,
            default => $workspaceId !== null && in_array($workspaceId, array_map('trim', explode(',', $setting)), true),
        };

        // System Lab workspaces (ADR 0014) get every feature: the Lab is there to exercise all of them
        return $on || ($workspaceId !== null && (bool) DB::table('workspaces')->where('id', $workspaceId)->value('sandbox'));
    }
}
