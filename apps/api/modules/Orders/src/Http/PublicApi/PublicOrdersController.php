<?php

declare(strict_types=1);

namespace Modules\Orders\Http\PublicApi;

use App\Support\Developer\PublicInput;
use App\Support\Http\CursorPage;
use App\Support\Http\KeyIdempotency;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\Addresses\Application\AddressRules;
use Modules\Addresses\Application\WorkspaceCountries;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\PublicOrder;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Orders through the public API (#284): list and read (`orders:read`); create, fix the address or note, and cancel
 * (`orders:write`). Created orders are numbered like orders made in Trik (source `chat`) and go through confirmation
 * like any other. Cancelling follows the order rules: only from a status that may still be cancelled (409
 * `invalid-transition` once shipped or final). Store orders keep their store's write-back. Phones masked without
 * `contacts.pii`.
 */
final class PublicOrdersController
{
    public function index(Request $request): JsonResponse
    {
        $in = PublicInput::query($request, [
            'status' => ['sometimes', Rule::in(array_map(fn (OrderStatus $s): string => $s->value, OrderStatus::cases()))],
            'source' => ['sometimes', Rule::in(array_map(fn (OrderSource $s): string => $s->value, OrderSource::cases()))],
            'external_id' => ['sometimes', 'string', 'max:255'], 'contact_id' => ['sometimes', 'uuid'], 'updated_since' => PublicInput::sinceRule(),
        ]);
        $since = PublicInput::since($in['updated_since'] ?? null);
        $page = Order::query()
            ->when(isset($in['status']), fn ($q) => $q->where('status', $in['status']))
            ->when(isset($in['source']), fn ($q) => $q->where('source', $in['source']))
            ->when(isset($in['external_id']), fn ($q) => $q->where('external_id', $in['external_id']))
            ->when(isset($in['contact_id']), fn ($q) => $q->where('contact_id', $in['contact_id']))
            ->when($since !== null, fn ($q) => $q->where('updated_at', '>=', $since))
            ->orderByDesc('placed_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['placed_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (Order $o): array => self::present($o));
    }

    public function show(string $order, OrderReader $orders): JsonResponse
    {
        return response()->json(['data' => self::present(self::find($order), $orders->items($order))]);
    }

    public function store(Request $request, RecordOrder $record, OrderReader $orders, KeyIdempotency $idempotency): JsonResponse
    {
        $caller = PublicInput::caller($request);

        return $idempotency->run($request, 'developer:idem:', $caller->workspaceId.'|'.($caller->sandbox ? 'test' : 'live'), 'public-api', function () use ($request, $record, $orders, $caller): JsonResponse {
            $data = PublicInput::validate($request->all(), [
                'customer' => ['required', 'array:phone,name'], 'customer.phone' => ['required', 'string', 'max:32'], 'customer.name' => ['nullable', 'string', 'max:255'],
                'items' => ['required', 'array', 'min:1', 'max:100'],
                'items.*' => ['array:title,sku,variant,quantity,unit_price'],
                'items.*.title' => ['required', 'string', 'max:255'], 'items.*.sku' => ['nullable', 'string', 'max:100'], 'items.*.variant' => ['nullable', 'string', 'max:255'],
                'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'], 'items.*.unit_price' => ['required', 'integer', 'min:0', 'max:100000000'],
                'shipping' => ['sometimes', 'integer', 'min:0', 'max:100000000'], 'discount' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
                'payment_method' => ['sometimes', 'in:cod,prepaid'], 'note' => ['nullable', 'string', 'max:2000'],
                ...AddressRules::for('address'),
            ], ['customer', 'items', 'shipping', 'discount', 'payment_method', 'note', 'address']);
            try {
                $phone = PhoneNumber::fromString((string) $data['customer']['phone'], app(WorkspaceCountries::class)->callingCode(app(TenantContext::class)->id()))->digits;
            } catch (InvalidArgumentException) {
                throw Problem::unprocessable('invalid-phone', 'That is not a valid phone number. Use the international form: +201012345678.');
            }
            $input = new OrderInput(
                source: OrderSource::Chat, externalId: null, number: null, customerPhone: $phone, customerName: $data['customer']['name'] ?? null,
                address: Address::fromArray($data['address'] ?? null),
                items: array_values(array_map(fn (array $i): OrderItemInput => new OrderItemInput((string) $i['title'], (int) $i['quantity'], (int) $i['unit_price'], $i['sku'] ?? null, $i['variant'] ?? null), $data['items'])),
                placedAt: now(), currency: app(WorkspaceLocale::class)->get($caller->workspaceId)['currency'], shipping: (int) ($data['shipping'] ?? 0), discount: (int) ($data['discount'] ?? 0),
                paymentMethod: $data['payment_method'] ?? 'cod', note: $data['note'] ?? null,
            );
            if ($caller->sandbox) {
                return response()->json(['data' => ['id' => null, 'status' => 'sandbox', 'total' => $input->grandTotal(), 'currency' => $input->currency]], 201);
            }
            try {
                $order = $record->handle($input);
            } catch (InvalidArgumentException $e) {
                throw Problem::invalid(['order' => [$e->getMessage()]]);
            }

            return response()->json(['data' => self::present($order, $orders->items($order->id))], 201);
        }, 'Send an Idempotency-Key header, the same on retries of one order.');
    }

    /** Fix the address (it is read and scored again), flag it, or change the note. */
    public function update(Request $request, string $order, ManageOrder $manage): JsonResponse
    {
        $model = self::find($order);
        $data = PublicInput::validate($request->all(), [
            'address_needs_fix' => ['sometimes', 'boolean'], 'note' => ['sometimes', 'nullable', 'string', 'max:2000'], ...AddressRules::for('address'),
        ], ['address', 'address_needs_fix', 'note']);
        if (PublicInput::caller($request)->sandbox) {
            return response()->json(['data' => self::present($model)]);
        }
        if (isset($data['address'])) {
            $model = $manage->fixAddress($model, Address::fromArray($data['address']), null);
        } elseif (array_key_exists('address_needs_fix', $data)) {
            $model = $manage->flagAddress($model, (bool) $data['address_needs_fix'], null);
        }
        if (array_key_exists('note', $data)) {
            $model = $manage->note($model, $data['note'], null);
        }

        return response()->json(['data' => self::present($model)]);
    }

    public function cancel(Request $request, string $order, ManageOrder $manage): JsonResponse
    {
        $model = self::find($order);
        $data = PublicInput::validate($request->all(), [
            'reason' => ['nullable', 'string', 'max:500'], 'reason_code' => ['nullable', Rule::in(CancelReason::values())],
        ], ['reason', 'reason_code']);
        if (! $model->status->canMoveTo(OrderStatus::Cancelled)) {
            throw Problem::conflict('invalid-transition', "An order that is {$model->status->value} can't be cancelled.");
        }
        if (PublicInput::caller($request)->sandbox) {
            return response()->json(['data' => self::present($model)]);
        }

        return response()->json(['data' => self::present($manage->moveTo($model, OrderStatus::Cancelled, null, 'agent',
            reason: $data['reason'] ?? null, reasonCode: CancelReason::tryFrom((string) ($data['reason_code'] ?? ''))))]);
    }

    /**
     * @param  list<array{title: string, variant: string|null, quantity: int, sku: string|null}>|null  $items
     * @return array<string, mixed>
     */
    private static function present(Order $o, ?array $items = null): array
    {
        return [...PublicOrder::present(OrderReader::snapshotOf($o)), ...($items !== null ? ['items' => $items] : [])];
    }

    private static function find(string $id): Order
    {
        return Order::query()->whereKey($id)->first() ?? throw Problem::notFound();
    }
}
