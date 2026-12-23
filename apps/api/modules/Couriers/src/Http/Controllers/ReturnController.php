<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Couriers\Application\ReturnQueue;
use Modules\Couriers\Application\Returns;
use Modules\Couriers\Domain\ReturnReason;
use Modules\Couriers\Domain\ReturnStatus;
use Modules\Couriers\Infrastructure\Models\ReturnRequest;
use Modules\Orders\Application\OrderReader;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Returns and exchanges (#197). */
final class ReturnController
{
    /**
     * The returns queue, newest first, with each order's number and customer name (never the phone), and in `counts` how
     * many returns each status, kind, reason and courier has under the other filters.
     */
    public function index(Request $request, Returns $returns, ReturnQueue $queue, OrderReader $orders): JsonResponse
    {
        /** @var array<string, string> $filters */
        $filters = $request->validate(ReturnQueue::rules());
        $page = $queue->filtered($filters)
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        /** @var list<ReturnRequest> $rows */
        $rows = array_values($page->items());
        $shown = $returns->many($rows);
        $found = $orders->many(array_map(fn (ReturnRequest $r): string => $r->order_id, $rows));
        $response = CursorPage::response($page, fn (ReturnRequest $r): array => [
            ...$shown[$r->id],
            'order_number' => isset($found[$r->order_id]) ? $found[$r->order_id]->number : null,
            'customer_name' => isset($found[$r->order_id]) ? $found[$r->order_id]->customerName : null,
            'courier' => isset($found[$r->order_id]) ? $found[$r->order_id]->courier : null,
        ]);

        return $response->setData([...(array) $response->getData(true), 'counts' => $queue->counts($filters)]);
    }

    public function forOrder(string $order, OrderReader $orders, Returns $returns): JsonResponse
    {
        $found = $orders->find($order) ?? throw Problem::notFound();

        return response()->json(['data' => array_map(fn (ReturnRequest $r): array => $returns->toApi($r), $returns->forOrder($found->id))]);
    }

    public function show(string $return, Returns $returns): JsonResponse
    {
        return response()->json(['data' => $returns->toApi($returns->find($return))]);
    }

    /** JSON, or multipart with `photos[]` (JPEG, PNG or WebP by their bytes). */
    public function store(Request $request, string $order, Returns $returns): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['return', 'exchange'])],
            'reason_code' => ['required', Rule::in(ReturnReason::values())],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'items' => ['sometimes', 'array', 'min:1', 'max:50'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'photos' => ['sometimes', 'array', 'max:'.Returns::MAX_PHOTOS],
            'photos.*' => ['file'],
        ]);
        $actor = $request->user()?->getAuthIdentifier();
        /** @var list<array{title: string, quantity: int}>|null $items */
        $items = isset($data['items']) ? array_values(array_map(fn (array $i): array => ['title' => (string) $i['title'], 'quantity' => (int) $i['quantity']], $data['items'])) : null;
        $photos = array_values(array_filter((array) $request->file('photos', []), fn (mixed $f): bool => $f instanceof UploadedFile));
        $return = $returns->request($order, $data['kind'], ReturnReason::from($data['reason_code']), $data['reason'] ?? null, $items, $photos, is_string($actor) ? $actor : null);

        return response()->json(['data' => $returns->toApi($return)], 201);
    }

    public function approve(Request $request, string $return, Returns $returns): JsonResponse
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $returns->toApi($returns->approve($return, $data['note'] ?? null, self::actor($request)))]);
    }

    public function reject(Request $request, string $return, Returns $returns): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $returns->toApi($returns->reject($return, $data['note'], self::actor($request)))]);
    }

    public function cancel(Request $request, string $return, Returns $returns): JsonResponse
    {
        return response()->json(['data' => $returns->toApi($returns->cancel($return, self::actor($request)))]);
    }

    public function pickup(Request $request, string $return, Returns $returns): JsonResponse
    {
        $data = $request->validate(['account_id' => ['sometimes', 'nullable', 'uuid']]);

        return response()->json(['data' => $returns->toApi($returns->bookPickup($return, $data['account_id'] ?? null, self::actor($request)))]);
    }

    public function receive(Request $request, string $return, Returns $returns): JsonResponse
    {
        return response()->json(['data' => $returns->toApi($returns->receive($return, self::actor($request)))]);
    }

    public function resolve(Request $request, string $return, Returns $returns): JsonResponse
    {
        $data = $request->validate([
            'resolution' => ['required', Rule::in(['refunded', 'exchanged', 'closed'])],
            'refund_amount' => ['required_if:resolution,refunded', 'integer', 'min:0'],
            'refund_method' => ['required_if:resolution,refunded', Rule::in(['cash', 'wallet', 'bank', 'gateway', 'store_credit'])],
            'refund_reference' => ['sometimes', 'nullable', 'string', 'max:128'],
            'exchange_order_id' => ['sometimes', 'nullable', 'uuid'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $returns->toApi($returns->resolve($return, ReturnStatus::from($data['resolution']), $data, self::actor($request)))]);
    }

    public function photo(string $return, string $n, Returns $returns): StreamedResponse
    {
        $photo = $returns->photo($return, (int) $n);
        $disk = Storage::disk($photo['disk']);
        if (! $disk->exists($photo['path'])) {
            throw Problem::notFound();
        }

        return $disk->response($photo['path'], null, [
            'Content-Type' => $photo['mime'],
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    private static function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
