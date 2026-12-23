<?php

declare(strict_types=1);

namespace Modules\Orders\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Orders\Application\BoardFilters;
use Modules\Orders\Application\OrderExports;
use Modules\Orders\Application\OrderListFilters;
use Modules\Orders\Domain\BoardStage;
use Modules\Orders\Infrastructure\Models\OrderExport;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV exports of the orders list and the confirmation board (W3, W5): owners and admins, built in the queue. */
final class ExportController
{
    /** The last 20, whoever asked. */
    public function index(OrderExports $exports): JsonResponse
    {
        return response()->json(['data' => OrderExport::query()->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn (OrderExport $e): array => $exports->present($e))->values()->all()]);
    }

    /** `kind: orders` takes the list's filters, `kind: board` the board's and `stage` (every open column without it). */
    public function store(Request $request, OrderExports $exports, OrderListFilters $list, BoardFilters $board): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $kind = $request->validate(['kind' => ['required', Rule::in(OrderExports::KINDS)]])['kind'];
        if ($kind === 'board') {
            /** @var array<string, mixed> $data */
            $data = $request->validate(['stage' => ['sometimes', Rule::enum(BoardStage::class)], ...BoardFilters::rules()]);
            $filters = [...$board->normalize($data, $userId), 'stages' => isset($data['stage']) ? [(string) $data['stage']]
                : [BoardStage::New->value, BoardStage::AwaitingCustomer->value, BoardStage::NeedsCall->value]];
        } else {
            /** @var array<string, mixed> $data */
            $data = $request->validate(OrderListFilters::rules(json: true));
            $filters = $list->normalize($data);
        }

        return response()->json(['data' => $exports->present($exports->request($userId, $kind === 'board' ? 'board' : 'orders', $filters))], 202);
    }

    public function download(Request $request, string $export, OrderExports $exports): StreamedResponse
    {
        $found = Str::isUuid($export) ? OrderExport::query()->find($export) : null;
        if ($found === null) {
            throw Problem::notFound();
        }
        $exports->authorizeDownload($found);
        if ($found->status !== 'ready' || $found->path === null || ($found->expires_at !== null && $found->expires_at->isPast())) {
            throw Problem::make(410, 'export-unavailable', 'This export is not ready or has expired.');
        }
        $actor = $request->user()?->getAuthIdentifier();
        $exports->audited('orders.export_downloaded', is_string($actor) ? $actor : null, ['export_id' => $found->id, 'kind' => $found->kind]);

        return Storage::disk($found->disk)->download($found->path, "trik-{$found->kind}-".$found->created_at?->format('Y-m-d').'.csv',
            ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }
}
