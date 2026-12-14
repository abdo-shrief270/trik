<?php

declare(strict_types=1);

namespace Modules\Orders\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Orders\Application\OrderChangeRequests;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderChangeRequest;

/** What customers asked to change over WhatsApp (#111), and a person's decision. */
final class ChangeRequestController
{
    public function index(string $order, OrderChangeRequests $changes): JsonResponse
    {
        $model = Order::query()->findOrFail($order);

        return response()->json(['data' => array_map(fn (OrderChangeRequest $r): array => $r->toApi(), $changes->forOrder($model->id))]);
    }

    /**
     * Applies the change in one call: the new items (or the request's proposal), optionally shipping and discount.
     * Telling the customer (`notify`, on by default) writes to them, so it needs `inbox.conversations.reply` too.
     */
    public function approve(Request $request, string $order, string $changeRequest, OrderChangeRequests $changes): JsonResponse
    {
        $data = $request->validate([
            'items' => ['sometimes', 'array', 'min:1', 'max:100'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.sku' => ['nullable', 'string', 'max:100'],
            'items.*.variant' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'shipping' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'discount' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'notify' => ['sometimes', 'boolean'],
        ]);
        $notify = (bool) ($data['notify'] ?? true);
        if ($notify) {
            Gate::authorize('inbox.conversations.reply');
        }
        $model = Order::query()->findOrFail($order);

        try {
            /** @var list<array<string, mixed>>|null $lines */
            $lines = isset($data['items']) ? array_values($data['items']) : null;
            $items = $lines === null ? null : array_map(fn (array $i): OrderItemInput => new OrderItemInput(
                (string) $i['title'], (int) $i['quantity'], (int) $i['unit_price'], isset($i['sku']) ? (string) $i['sku'] : null, isset($i['variant']) ? (string) $i['variant'] : null,
            ), $lines);
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['items' => [$e->getMessage()]]);
        }

        $approved = $changes->approve($model->id, $changeRequest, $items, isset($data['shipping']) ? (int) $data['shipping'] : null,
            isset($data['discount']) ? (int) $data['discount'] : null, $notify, $this->actor($request));

        return response()->json(['data' => $approved->toApi()]);
    }

    public function reject(Request $request, string $order, string $changeRequest, OrderChangeRequests $changes): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $model = Order::query()->findOrFail($order);

        return response()->json(['data' => $changes->reject($model->id, $changeRequest, $data['reason'] ?? null, $this->actor($request))->toApi()]);
    }

    private function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
