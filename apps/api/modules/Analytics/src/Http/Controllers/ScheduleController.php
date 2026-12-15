<?php

declare(strict_types=1);

namespace Modules\Analytics\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Analytics\Application\Reports;
use Modules\Analytics\Application\ReportSchedules;
use Modules\Analytics\Infrastructure\Models\ReportSchedule;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Scheduled reports (#227): owners and admins. */
final class ScheduleController
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => ReportSchedule::query()->orderBy('created_at')->orderBy('id')->get()->map(fn (ReportSchedule $s): array => $s->toApi())->values()]);
    }

    public function store(Request $request, ReportSchedules $schedules, WorkspaceLocale $locale, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'report' => ['required', Rule::in(Reports::NAMES)],
            'frequency' => ['required', Rule::in(['weekly', 'monthly'])],
            'recipients' => ['required', 'array', 'min:1', 'max:20'],
            'recipients.*' => ['required', 'uuid'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
        $ws = $tenant->require();
        /** @var list<string> $recipients */
        $recipients = array_values(array_unique(array_map('strval', $data['recipients'])));
        $schedules->checkRecipients($ws, $recipients);
        if (ReportSchedule::query()->count() >= (int) config('analytics.max_schedules', 20)) {
            throw Problem::conflict('report-schedule-limit', 'A workspace can have at most '.(int) config('analytics.max_schedules', 20).' scheduled reports.');
        }
        $schedule = ReportSchedule::query()->create([
            'report' => $data['report'],
            'frequency' => $data['frequency'],
            'recipients' => $recipients,
            'enabled' => (bool) ($data['enabled'] ?? true),
            'next_run_at' => $schedules->nextRun((string) $data['frequency'], $locale->timezone($ws), CarbonImmutable::now()),
            'created_by' => (string) $request->user()?->getAuthIdentifier(),
        ]);

        return response()->json(['data' => $schedule->toApi()], 201);
    }

    public function update(Request $request, string $schedule, ReportSchedules $schedules, WorkspaceLocale $locale, TenantContext $tenant): JsonResponse
    {
        $model = ReportSchedule::query()->findOrFail($schedule);
        $data = $request->validate([
            'report' => ['sometimes', Rule::in(Reports::NAMES)],
            'frequency' => ['sometimes', Rule::in(['weekly', 'monthly'])],
            'recipients' => ['sometimes', 'array', 'min:1', 'max:20'],
            'recipients.*' => ['required', 'uuid'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
        $ws = $tenant->require();
        if (isset($data['recipients'])) {
            $recipients = array_values(array_unique(array_map('strval', $data['recipients'])));
            $schedules->checkRecipients($ws, $recipients);
            $model->recipients = $recipients;
        }
        if (isset($data['report'])) {
            $model->report = (string) $data['report'];
        }
        if (isset($data['enabled'])) {
            $model->enabled = (bool) $data['enabled'];
        }
        if (isset($data['frequency']) && $data['frequency'] !== $model->frequency) {
            $model->frequency = (string) $data['frequency'];
            $model->next_run_at = Carbon::instance($schedules->nextRun($model->frequency, $locale->timezone($ws), CarbonImmutable::now()));
        }
        $model->save();

        return response()->json(['data' => $model->toApi()]);
    }

    public function destroy(string $schedule): Response
    {
        ReportSchedule::query()->findOrFail($schedule)->delete();

        return response()->noContent();
    }
}
