<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Http\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Couriers\Domain\RescueStatus;
use Modules\Couriers\Infrastructure\Models\Rescue;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Orders\Application\OrderReader;

/**
 * The workspace's delivery rescues in one list (W9): by default the open ones (waiting to be sent, sent and waiting
 * for the customer, waiting for the corrected address, or needing a person), newest first, with the order's number,
 * customer name and courier; `status` picks one status instead. Never the customer's phone or address words (the order and the
 * conversation have them, behind their own permissions).
 */
final class RescueController
{
    public const array OPEN = ['scheduled', 'sent', 'awaiting_address', 'needs_agent'];

    public function index(Request $request, OrderReader $orders): JsonResponse
    {
        $request->validate(['status' => ['sometimes', Rule::in(['open', ...array_map(fn (RescueStatus $s): string => $s->value, RescueStatus::cases())])]]);
        $status = $request->string('status', 'open')->toString();
        $page = Rescue::query()
            ->when($status === 'open', fn ($q) => $q->whereIn('status', self::OPEN), fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));
        $couriers = $page->items() === [] ? [] : Shipment::query()->whereIn('id', array_map(fn (Rescue $r): string => $r->shipment_id, $page->items()))->pluck('provider', 'id')->all();
        $found = $orders->many(array_values(array_unique(array_map(fn (Rescue $r): string => $r->order_id, $page->items()))));

        return CursorPage::response($page, fn (Rescue $r): array => [
            ...$r->toApi(),
            'order_id' => $r->order_id,
            'order_number' => isset($found[$r->order_id]) ? $found[$r->order_id]->number : null,
            'customer_name' => isset($found[$r->order_id]) ? $found[$r->order_id]->customerName : null,
            'courier' => $couriers[$r->shipment_id] ?? null,
        ]);
    }
}
