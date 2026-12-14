<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Commerce\Application\ReplayStoreWebhooks;
use Modules\Platform\Application\FailedJobs;
use Modules\Platform\Application\OperationsStatus;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\SystemHealth;
use Modules\WhatsApp\Application\ReplayWebhookEvents;
use stdClass;

/** System health, failed jobs and webhook replay (#425, ADR 0013 §8). Writes need a reason and a fresh code; audited. */
final class HealthController
{
    public function show(SystemHealth $health): JsonResponse
    {
        return response()->json(['data' => $health->snapshot()]);
    }

    /** Backups and releases (#426), from the server's status files. */
    public function operations(OperationsStatus $status): JsonResponse
    {
        return response()->json(['data' => $status->snapshot()]);
    }

    public function failedJobs(Request $request, FailedJobs $jobs): JsonResponse
    {
        $q = $request->validate(['job' => ['sometimes', 'string', 'max:200'], 'queue' => ['sometimes', 'string', 'max:100']]);
        $page = $jobs->list($q['job'] ?? null, $q['queue'] ?? null, CursorPage::perPage($request), CursorPage::cursor($request, ['failed_at' => 'datetime', 'id' => 'int']));

        return response()->json([
            'data' => array_map(fn (stdClass $row): array => $jobs->present($row), $page->items),
            'meta' => [
                'per_page' => $page->perPage,
                'next_cursor' => $page->next?->encode(),
                'prev_cursor' => $page->previous?->encode(),
                'searched_back_to' => $page->searchedBackTo?->toIso8601String(),
                'partial' => $page->partial,
            ],
        ]);
    }

    public function failedJobsAction(Request $request, FailedJobs $jobs, PlatformAudit $audit, StaffContext $staff): JsonResponse
    {
        $action = (string) $request->route('action');
        $in = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.FailedJobs::MAX_IDS],
            'ids.*' => ['required', 'uuid', 'distinct'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        /** @var list<string> $ids */
        $ids = array_values($in['ids']);
        $done = $action === 'retry' ? $jobs->retry($ids) : $jobs->forget($ids);
        $audit->record("failed_jobs.{$action}", (string) $staff->email(), null, null, null, $in['reason'], ['ids' => $done, 'count' => count($done)]);

        return response()->json(['data' => ['count' => count($done), 'ids' => $done]]);
    }

    public function replay(Request $request, string $workspace, TenantContext $tenant, PlatformAudit $audit, StaffContext $staff): JsonResponse
    {
        if (! Str::isUuid($workspace) || ! Catalog::table('workspaces')->where('id', $workspace)->exists()) {
            throw Problem::notFound();
        }
        $in = $request->validate([
            'source' => ['required', Rule::in(['whatsapp', 'commerce', 'all'])],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $counts = $tenant->run($workspace, fn (): array => [
            'whatsapp' => in_array($in['source'], ['whatsapp', 'all'], true) ? app(ReplayWebhookEvents::class)->handle($workspace) : 0,
            'commerce' => in_array($in['source'], ['commerce', 'all'], true) ? app(ReplayStoreWebhooks::class)->handle($workspace) : 0,
        ]);
        $audit->record('webhooks.replayed', (string) $staff->email(), ['workspace', $workspace], $workspace, null, $in['reason'], ['source' => $in['source'], ...$counts]);

        return response()->json(['data' => $counts]);
    }
}
