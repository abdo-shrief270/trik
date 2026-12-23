<?php

declare(strict_types=1);

namespace Modules\Search\Http;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Search\Application\CommandSearch;

/**
 * `GET /v1/search?q=` (M5): the command bar. Any member may call it; what each section shows follows their own
 * permissions (CommandSearch). `search.per_minute` (default 90) searches a person a minute in a workspace, counted after
 * the workspace check (here, not route middleware).
 */
final class SearchController
{
    public function __invoke(Request $request, CommandSearch $search, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'limit' => ['sometimes', 'integer', 'between:1,'.CommandSearch::MAX_LIMIT],
        ]);
        $ws = $tenant->require();
        $key = 'command-search:'.$ws.':'.(string) $request->user()?->getAuthIdentifier();
        $perMinute = (int) config('trik.search.per_minute', 90);
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            throw new Problem(429, 'too-many-searches', 'Too Many Requests', 'Too many searches. Try again in a minute.', [], ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::hit($key, 60);
        $q = trim((string) preg_replace('/\s+/u', ' ', (string) $data['q']));

        return response()->json(['data' => $search->search($ws, $q, (int) ($data['limit'] ?? 5), fn (string $permission): bool => Gate::allows($permission))])
            ->header('Cache-Control', 'no-store');
    }
}
