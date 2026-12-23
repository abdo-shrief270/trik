<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\SecurityChanges;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Application\UserDirectory;
use Modules\Platform\Infrastructure\Models\AuditEvent;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The platform audit log and the staff list, for staff with the permissions (ADR 0013 §7, §2). */
final class AuditController
{
    /** How many rows one CSV export holds at most, and the widest window it may cover. */
    public const int EXPORT_ROWS = 10_000;

    public const int EXPORT_DAYS = 92;

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $page = $this->query($filters)
            ->orderByDesc('at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (AuditEvent $e): array => [
            'id' => $e->id,
            'at' => $e->at->toIso8601String(),
            'actor' => $e->actor,
            'staff_user_id' => $e->staff_user_id,
            'action' => $e->action,
            'target' => $e->target_type !== null ? ['type' => $e->target_type, 'id' => $e->target_id] : null,
            'workspace_id' => $e->workspace_id,
            'organization_id' => $e->organization_id,
            'reason' => $e->reason,
            'request' => $e->request,
            'data' => $e->data,
            'data_summary' => PlatformAudit::dataSummary($e->data),
            'step_up' => ($e->request['step_up'] ?? false) === true,
        ]);
    }

    /**
     * The same filters as CSV (ui-refresh H19): at most EXPORT_ROWS rows of at most EXPORT_DAYS days (the last 30 when
     * no `from` is given), newest first. Columns are facts only: the network (a.b.*.*), never a full IP, a user agent or
     * the raw data. Cells that a spreadsheet would read as a formula are prefixed with a quote. The export itself is
     * audited (`audit.exported`, with the filters) before the first row is sent.
     */
    public function export(Request $request, PlatformAudit $audit, StaffContext $staff): StreamedResponse
    {
        $filters = $this->filters($request);
        $from = isset($filters['from']) ? Carbon::parse($filters['from']) : now()->subDays(30);
        $to = isset($filters['to']) ? Carbon::parse($filters['to']) : now();
        if ($from->diffInDays($to) > self::EXPORT_DAYS) {
            throw Problem::invalid(['from' => ['An export covers at most '.self::EXPORT_DAYS.' days.']]);
        }
        $filters['from'] = $from->toIso8601String();
        // no `to`: up to now, unbounded (an ISO string drops the microseconds of this very second)
        $audit->record('audit.exported', (string) $staff->email(), null, null, null, null, ['filters' => $filters, 'limit' => self::EXPORT_ROWS]);
        $query = $this->query($filters)->orderByDesc('at')->orderByDesc('id')->limit(self::EXPORT_ROWS);

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['at', 'actor', 'staff_user_id', 'action', 'target_type', 'target_id', 'workspace_id', 'organization_id', 'reason', 'step_up', 'network', 'summary'], escape: '');
            foreach ($query->cursor() as $e) {
                /** @var AuditEvent $e */
                $summary = PlatformAudit::dataSummary($e->data) ?? [];
                $ip = $e->request['ip'] ?? null;
                fputcsv($out, array_map(self::cell(...), [
                    $e->at->utc()->toIso8601String(), $e->actor, $e->staff_user_id, $e->action, $e->target_type, $e->target_id,
                    $e->workspace_id, $e->organization_id, $e->reason, ($e->request['step_up'] ?? false) === true ? 'yes' : 'no',
                    is_string($ip) && $ip !== '' ? UserDirectory::network($ip) : null,
                    implode('; ', array_map(fn (string $k, string $v): string => "{$k}={$v}", array_keys($summary), $summary)),
                ]), escape: '');
            }
            fclose($out);
        }, 'trik-hq-audit-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return $request->validate([
            'staff_user_id' => ['sometimes', 'uuid'],
            'workspace_id' => ['sometimes', 'uuid'],
            'action' => ['sometimes', 'string', 'max:80'],
            'target_type' => ['sometimes', 'string', 'max:40'],
            'target_id' => ['sometimes', 'string', 'max:64'],
            // ui-refresh H19: only events on routes that needed a fresh code; actions only (no request rows); a window
            'step_up' => ['sometimes', 'boolean'],
            'actions_only' => ['sometimes', 'boolean'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<AuditEvent>
     */
    private function query(array $filters): Builder
    {
        return AuditEvent::query()
            ->when($filters['staff_user_id'] ?? null, fn ($q, $v) => $q->where('staff_user_id', $v))
            ->when($filters['workspace_id'] ?? null, fn ($q, $v) => $q->where('workspace_id', $v))
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', $v))
            ->when($filters['target_type'] ?? null, fn ($q, $v) => $q->where('target_type', $v))
            ->when($filters['target_id'] ?? null, fn ($q, $v) => $q->where('target_id', $v))
            ->when(filter_var($filters['step_up'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($q) => $q->whereRaw("(request->>'step_up') = 'true'"))
            ->when(filter_var($filters['actions_only'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($q) => $q->where('action', '<>', 'request'))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('at', '>=', Carbon::parse((string) $v)))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('at', '<', Carbon::parse((string) $v)));
    }

    /** A CSV cell: text a spreadsheet would run as a formula (=, +, -, @, tab, carriage return) gets a leading quote. */
    public static function cell(mixed $v): string
    {
        $text = $v === null ? '' : (is_scalar($v) ? (string) $v : '');

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    /** One user's security changes (#515), for `platform.users.audit`: only rows targeting this user, no request or raw data. */
    public function user(Request $request, string $user, SecurityChanges $changes): JsonResponse
    {
        $in = $request->validate(['action' => ['sometimes', 'string', Rule::in(SecurityChanges::ACTIONS)]]);
        if (! Str::isUuid($user) || ! Catalog::table('users')->where('id', $user)->exists()) {
            throw Problem::notFound();
        }

        $page = $changes->page($user, $in['action'] ?? null, CursorPage::perPage($request), CursorPage::cursor($request, ['at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, SecurityChanges::present(...));
    }

    public function staff(StaffDirectory $staff): JsonResponse
    {
        return response()->json(['data' => $staff->active()]);
    }

    /** Every platform permission and which roles hold it, read from PlatformRole (ui-refresh H18). */
    public function roles(): JsonResponse
    {
        return response()->json(['data' => StaffDirectory::roleMap()]);
    }
}
