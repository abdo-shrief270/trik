<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Modules\Analytics\Application\CsvFile;
use Modules\Analytics\Application\Reports;
use Modules\Team\Application\Targets;
use Symfony\Component\HttpFoundation\Response;

/** The reports (#140–#145) and their CSV exports (#227). Days in the workspace's time zone. */
final class ReportsController
{
    public function dashboard(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate(['source' => ['sometimes', 'string', 'max:20']]);

        return response()->json(['data' => $reports->dashboard($tenant->require(), $in['source'] ?? null)]);
    }

    public function funnel(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $this->filters($request);

        return response()->json(['data' => $reports->funnel($reports->range($tenant->require(), $in['from'] ?? null, $in['to'] ?? null), Reports::group($in['by'] ?? null))]);
    }

    /** Everyone's rows with `analytics.reports.view`; otherwise (agents) only your own. */
    public function agents(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $this->filters($request);
        $userId = (string) $request->user()?->getAuthIdentifier();
        $only = Gate::allows('analytics.reports.view') ? null : $userId;

        return response()->json(['data' => $reports->agents($tenant->require(), $reports->range($tenant->require(), $in['from'] ?? null, $in['to'] ?? null, 92), $only, self::revenueOf($userId))]);
    }

    public function campaigns(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $this->filters($request);

        $perPage = $request->filled('per_page') ? CursorPage::perPage($request) : CursorPage::MAX_PER_PAGE;
        $range = $reports->range($tenant->require(), $in['from'] ?? null, $in['to'] ?? null);
        $cursor = CursorPage::cursor($request, ['started_at' => 'datetime', 'id' => 'uuid']);
        $page = $reports->campaignsPage($range, $perPage, $cursor);

        return response()->json(['data' => $page['rows'], 'meta' => ['per_page' => $perPage, 'next_cursor' => $page['next']?->encode(), 'prev_cursor' => $page['previous']?->encode(),
            // the whole period, once: with the first page
            ...($cursor === null ? ['totals' => $reports->campaignsTotals($range)] : [])]]);
    }

    public function campaign(Request $request, string $campaign, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate(['days' => ['sometimes', 'integer', 'between:1,30']]);
        $days = (int) ($in['days'] ?? config('analytics.attribution_days', 7));
        $result = $reports->campaign($tenant->require(), $campaign, max(1, min(30, $days)));

        return $result === null ? throw Problem::notFound() : response()->json(['data' => $result]);
    }

    public function costs(Request $request, Reports $reports, TenantContext $tenant): JsonResponse
    {
        $in = $this->filters($request);

        return response()->json(['data' => $reports->costs($tenant->require(), $reports->range($tenant->require(), $in['from'] ?? null, $in['to'] ?? null))]);
    }

    /** A report as CSV (#227). Rate-limited in the controller, after the workspace check. */
    public function export(Request $request, string $report, Reports $reports, TenantContext $tenant): Response
    {
        if (! in_array($report, Reports::NAMES, true)) {
            throw Problem::notFound();
        }
        $in = $this->filters($request);
        $ws = $tenant->require();
        $key = 'analytics-export:'.$ws.':'.$request->user()?->getAuthIdentifier();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many downloads: try again in a minute.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        $table = $reports->table($report, $ws, $in, self::revenueOf((string) $request->user()?->getAuthIdentifier()), Gate::allows('workspace.branches.view'));
        $name = "trik-{$report}-".now()->format('Y-m-d').'.csv';

        return response(CsvFile::render($table['columns'], $table['rows']), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Whose confirmed revenue the agents report shows (owner decision 2026-12-18, #582): everyone's with
     * `team.commission.view_all` (owners, admins, supervisors); otherwise only the caller's own (read-only sees the
     * other agents' counts, not their money).
     */
    private static function revenueOf(string $userId): ?string
    {
        return Gate::allows(Targets::VIEW_ALL) ? null : $userId;
    }

    /** @return array{from?: string, to?: string, by?: string, source?: string} */
    private function filters(Request $request): array
    {
        /** @var array{from?: string, to?: string, by?: string, source?: string} $in */
        $in = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'by' => ['sometimes', Rule::in(Reports::GROUPS)],
            'source' => ['sometimes', 'string', 'max:20'],
        ]);

        return $in;
    }
}
