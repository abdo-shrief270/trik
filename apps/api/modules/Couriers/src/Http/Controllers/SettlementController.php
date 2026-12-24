<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Couriers\Application\Settlements;
use Modules\Couriers\Infrastructure\Models\Settlement;
use Modules\Workspaces\Application\WorkspaceLocale;

/** Courier settlement reports (#202): imported from a sheet or read from the courier, then listed. */
final class SettlementController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['account_id' => ['sometimes', 'uuid']]);
        $page = Settlement::query()
            ->when($request->filled('account_id'), fn ($q) => $q->where('account_id', $request->string('account_id')->toString()))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (Settlement $s): array => $s->toApi());
    }

    public function show(string $settlement): JsonResponse
    {
        $found = (Str::isUuid($settlement) ? Settlement::query()->find($settlement) : null) ?? throw Problem::notFound();

        return response()->json(['data' => $found->toApi()]);
    }

    /** A settlement sheet (CSV, up to 2 MB). 201 imported, 200 when that report was imported before. */
    public function store(Request $request, Settlements $settlements, WorkspaceLocale $locale, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'uuid'],
            'file' => ['required', 'file', 'max:2048'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:128'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);
        $actor = $request->user()?->getAuthIdentifier();
        [$settlement, $created] = $settlements->importCsv($request->file('file'), $data['account_id'], $data['reference'] ?? null, $data['currency'] ?? $locale->get($tenant->require())['currency'], is_string($actor) ? $actor : null);

        return response()->json(['data' => $settlement->toApi()], $created ? 201 : 200);
    }

    /** Reads a period's settlements from the courier (where it has an API for them). */
    public function sync(Request $request, string $account, Settlements $settlements): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
        ]);
        $from = new DateTimeImmutable($data['from']);
        $to = new DateTimeImmutable($data['to']);
        if ($from->diff($to)->days > 92) {
            throw Problem::invalid(['from' => ['At most three months at a time.']]);
        }
        $actor = $request->user()?->getAuthIdentifier();
        $result = $settlements->sync($account, $from, $to, is_string($actor) ? $actor : null);

        return response()->json(['data' => array_map(fn (Settlement $s): array => $s->toApi(), $result['settlements']),
            'meta' => ['imported' => $result['imported'], 'existing' => $result['existing']]]);
    }
}
