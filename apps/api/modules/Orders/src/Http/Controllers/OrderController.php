<?php

declare(strict_types=1);

namespace Modules\Orders\Http\Controllers;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Profit\OrderProfits;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\Addresses\Application\AddressRules;
use Modules\Addresses\Domain\Address;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderCounts;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderListFilters;
use Modules\Orders\Application\OrderPresenter;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderEvent;
use Modules\Workspaces\Application\WorkspaceLocale;

final class OrderController
{
    /**
     * The orders list, newest first, with the filters of OrderListFilters. Each row has its net profit where the reader
     * may see it (one query for the page).
     */
    public function index(Request $request, OrderPresenter $presenter, OrderListFilters $filters, OrderProfits $profits): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(OrderListFilters::rules());

        $page = $filters->apply(Order::query(), $filters->normalize($data))
            ->orderByDesc('placed_at')
            ->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['placed_at' => 'datetime', 'id' => 'uuid']));

        /** @var list<Order> $orders */
        $orders = array_values($page->items());
        $ids = array_map(fn (Order $o): string => $o->id, $orders);
        $shown = array_combine($ids, $presenter->many($orders));
        if ($profits->visible()) {
            $net = $profits->forOrders($ids);
            foreach ($ids as $id) {
                $shown[$id]['net_profit'] = $net[$id] ?? null; // null: not computed yet
            }
        }

        return CursorPage::response($page, fn (Order $o): array => $shown[$o->id]);
    }

    /**
     * Up to 100 orders by id in one request (courier labels): `ids`, comma-separated, answered in the order asked for.
     * Ids this workspace doesn't have are in `meta.missing`, whoever else may have them.
     */
    public function byIds(Request $request, OrderPresenter $presenter): JsonResponse
    {
        $raw = $request->validate(['ids' => ['required', 'string', 'max:4000']])['ids'];
        $ids = array_values(array_unique(array_filter(array_map(fn (string $id): string => strtolower(trim($id)), explode(',', $raw)), fn (string $id): bool => $id !== '')));
        if ($ids === [] || count($ids) > 100 || array_filter($ids, fn (string $id): bool => ! Str::isUuid($id)) !== []) {
            throw Problem::invalid(['ids' => ['Send 1 to 100 order ids, separated by commas.']]);
        }
        /** @var array<string, Order> $found */
        $found = Order::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
        $have = array_values(array_filter($ids, fn (string $id): bool => isset($found[$id])));

        return response()->json([
            'data' => $presenter->many(array_map(fn (string $id): Order => $found[$id], $have)),
            'meta' => ['missing' => array_values(array_diff($ids, $have))],
        ]);
    }

    /** How many orders each filter value holds, under the same filters as the list (cached a few seconds). */
    public function counts(Request $request, OrderListFilters $filters, OrderCounts $counts): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(OrderListFilters::rules());

        return response()->json(['data' => $counts->of($filters->normalize($data))]);
    }

    /** Create an order from chat (#105): for a contact, or a phone number. */
    public function store(Request $request, RecordOrder $record, ContactDirectory $contacts, OrderPresenter $presenter, WorkspaceLocale $locale, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'contact_id' => ['nullable', 'required_without:customer_phone', 'uuid'],
            'customer_phone' => ['nullable', 'required_without:contact_id', 'string', 'max:32'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.title' => ['required', 'string', 'max:255'],
            'items.*.sku' => ['nullable', 'string', 'max:100'],
            'items.*.variant' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'shipping' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'discount' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'payment_method' => ['sometimes', 'in:cod,prepaid'],
            'note' => ['nullable', 'string', 'max:2000'],
            ...AddressRules::for('address'),
        ]);

        $phone = $data['customer_phone'] ?? null;
        if ($phone === null) {
            $phone = $contacts->find([$data['contact_id']])[$data['contact_id']]['phone'] ?? throw Problem::invalid(['contact_id' => ['No such contact in this workspace.']]);
        }

        try {
            $order = $record->handle(new OrderInput(
                source: OrderSource::Chat,
                externalId: null,
                number: null,
                customerPhone: $phone,
                customerName: $data['customer_name'] ?? null,
                address: Address::fromArray($data['address'] ?? null),
                items: array_values(array_map(fn (array $i): OrderItemInput => new OrderItemInput(
                    (string) $i['title'], (int) $i['quantity'], (int) $i['unit_price'], $i['sku'] ?? null, $i['variant'] ?? null,
                ), $data['items'])),
                placedAt: now(),
                currency: $locale->get($tenant->require())['currency'], // what the form typed the amounts in
                shipping: (int) ($data['shipping'] ?? 0),
                discount: (int) ($data['discount'] ?? 0),
                paymentMethod: $data['payment_method'] ?? 'cod',
                note: $data['note'] ?? null,
            ), $this->actor($request));
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['order' => [$e->getMessage()]]);
        }

        return response()->json(['data' => $presenter->one($order)], 201);
    }

    public function show(string $order, OrderPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->one(Order::query()->findOrFail($order))]);
    }

    /** Fix the address (structured, #344), flag it as needing a fix, or change the note. */
    public function update(Request $request, string $order, ManageOrder $manage, OrderPresenter $presenter, WorkspacePermissions $permissions, PermissionRegistry $registry, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'owner_id' => ['sometimes', 'nullable', 'uuid'],
            'address_needs_fix' => ['sometimes', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ...AddressRules::for('address'),
        ]);
        $model = Order::query()->findOrFail($order);
        $actor = $this->actor($request);

        if (isset($data['address'])) {
            $model = $manage->fixAddress($model, Address::fromArray($data['address']), $actor);
        } elseif (array_key_exists('address_needs_fix', $data)) {
            $model = $manage->flagAddress($model, (bool) $data['address_needs_fix'], $actor);
        }

        if (array_key_exists('note', $data)) {
            $model = $manage->note($model, $data['note'], $actor);
        }

        if (array_key_exists('owner_id', $data)) {
            $owner = $data['owner_id'];
            if ($owner !== null) {
                $access = $permissions->access($tenant->require(), $owner);
                if ($access === null || ! $registry->allows($access->grants, 'orders.orders.view')) {
                    throw Problem::unprocessable('owner-cannot-view', 'That person is not on this workspace\'s team or cannot see orders.');
                }
            }
            $model = $manage->assignOwner($model, $owner, $actor);
        }

        return response()->json(['data' => $presenter->one($model)]);
    }

    public function confirm(Request $request, string $order, ManageOrder $manage, OrderPresenter $presenter): JsonResponse
    {
        $model = $manage->moveTo(Order::query()->findOrFail($order), OrderStatus::Confirmed, $this->actor($request));

        return response()->json(['data' => $presenter->one($model)]);
    }

    public function cancel(Request $request, string $order, ManageOrder $manage, OrderPresenter $presenter): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'reason_code' => ['nullable', Rule::in(CancelReason::values())],
        ]);
        $model = $manage->moveTo(Order::query()->findOrFail($order), OrderStatus::Cancelled, $this->actor($request),
            reason: $data['reason'] ?? null, reasonCode: CancelReason::tryFrom((string) ($data['reason_code'] ?? '')));

        return response()->json(['data' => $presenter->one($model)]);
    }

    /** Everything that happened to the order, oldest first. */
    public function timeline(string $order): JsonResponse
    {
        $model = Order::query()->findOrFail($order);

        return response()->json(['data' => OrderEvent::query()->where('order_id', $model->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (OrderEvent $e): array => [
                'type' => $e->type,
                'actor_id' => $e->actor_id,
                'data' => $e->data,
                'at' => $e->created_at->toIso8601String(),
            ])->values()->all()]);
    }

    private function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
