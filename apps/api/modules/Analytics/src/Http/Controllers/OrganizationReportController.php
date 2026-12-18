<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Analytics\Application\CsvFile;
use Modules\Analytics\Application\OrganizationReport;
use Modules\Analytics\Application\ReportRange;
use Modules\Workspaces\Application\ActiveOrganization;
use Modules\Workspaces\Application\WorkspaceLocale;

/** The organization report across brands (#372), and its CSV. */
final class OrganizationReportController
{
    public function brands(Request $request, ActiveOrganization $active, OrganizationReport $report): JsonResponse
    {
        return response()->json(['data' => $report->brands($active->id(), $this->user($request), $this->range($request))]);
    }

    public function csv(Request $request, ActiveOrganization $active, OrganizationReport $report): Response
    {
        $key = 'organization-report:'.$active->id().':'.$this->user($request);
        if (RateLimiter::tooManyAttempts($key, 20)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many downloads: try again in a minute.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
        $rows = OrganizationReport::rows($report->brands($active->id(), $this->user($request), $this->range($request)));

        return response(CsvFile::render(array_keys($rows[0]), $rows), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="trik-brands-'.now()->format('Y-m-d').'.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function range(Request $request): ReportRange
    {
        $in = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'timezone' => ['sometimes', 'string', 'max:64', fn (string $a, mixed $v, \Closure $fail) => is_string($v) && WorkspaceLocale::validTimezone($v) ? null : $fail('Not a known time zone.')],
        ]);

        return ReportRange::of($in['from'] ?? null, $in['to'] ?? null, $in['timezone'] ?? WorkspaceLocale::DEFAULT_TIMEZONE);
    }

    private function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
