<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\AddressRules;
use Modules\Addresses\Domain\Address;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Creating an order inside a conversation (#112): the customer's name and phone come from the contact, the address
 * from what the customer gave last time (an address captured in chat or fixed by a person, else a confident one), so
 * the agent only adds the items. The order is linked to the conversation and enters through RecordOrder like any other
 * (the confirmation engine asks a COD order's customer to confirm it, with the summary, when it is on).
 */
final class ChatOrders
{
    public function __construct(
        private readonly RecordOrder $record,
        private readonly ContactDirectory $contacts,
        private readonly WorkspaceLocale $locale,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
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
        ];
    }

    /**
     * What the form starts with.
     *
     * @return array{customer_name: string|null, customer_phone: string, address: array<string, mixed>|null, address_source: string|null}
     */
    public function draft(string $contactId): array
    {
        $contact = $this->contacts->find([$contactId])[$contactId] ?? throw Problem::notFound();
        $previous = $this->previousAddress($contactId);
        $lastName = Order::query()->where('contact_id', $contactId)->whereNotNull('customer_name')->orderByDesc('placed_at')->value('customer_name');

        return [
            'customer_name' => $contact['name'] ?? (is_string($lastName) ? $lastName : null),
            'customer_phone' => $contact['phone'],
            'address' => $previous === null ? null : [
                ...$previous->deliveryAddress()->toArray(),
                'line' => $previous->deliveryAddress()->line(),
                'confidence' => $previous->address_fixed_at !== null ? null : $previous->address_confidence,
                'order_id' => $previous->id,
                'order_number' => $previous->number,
            ],
            'address_source' => $previous === null ? null : ($previous->address_fixed_at !== null ? 'fixed' : 'previous_order'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     * @return array{0: Order, 1: list<string>} the order, and the fields filled from the contact's history
     */
    public function create(string $conversationId, string $contactId, array $data, ?string $actorId, ?ChatOrderTerms $terms = null): array
    {
        $draft = $this->draft($contactId);
        $prefilled = [];

        $name = $data['customer_name'] ?? null;
        if ($name === null && $draft['customer_name'] !== null) {
            $name = $draft['customer_name'];
            $prefilled[] = 'customer_name';
        }
        $address = Address::fromArray(isset($data['address']) && is_array($data['address']) ? $data['address'] : null);
        if (! isset($data['address']) && $draft['address'] !== null) {
            $address = Address::fromArray(array_intersect_key($draft['address'], array_flip(['raw', 'country', 'region', 'governorate', 'area', 'street', 'building', 'floor', 'apartment', 'landmark'])));
            $prefilled[] = 'address';
        }

        /** @var list<array<string, mixed>> $items */
        $items = $data['items'];
        try {
            $order = $this->record->handle(new OrderInput(
                source: OrderSource::Chat,
                externalId: null,
                number: null,
                stockAccepted: ($data['stock_accepted'] ?? false) === true, // the order form's (not in rules() until it asks, #112)
                customerPhone: $draft['customer_phone'],
                customerName: is_string($name) ? $name : null,
                address: $address,
                items: array_values(array_map(fn (array $i): OrderItemInput => new OrderItemInput(
                    (string) $i['title'], (int) $i['quantity'], (int) $i['unit_price'], isset($i['sku']) ? (string) $i['sku'] : null, isset($i['variant']) ? (string) $i['variant'] : null,
                    // the catalogue reference of a chat checkout's line (#214); the inbox form never sends one (not in rules())
                    isset($i['external_id']) ? mb_substr((string) $i['external_id'], 0, 100) : null,
                ), $items)),
                placedAt: now(),
                // the chat checkout's currency (Selling, #214; not in rules()), else the workspace's (#296)
                currency: is_string($data['currency'] ?? null) ? $data['currency'] : $this->locale->get($this->tenant->require())['currency'],
                shipping: (int) ($data['shipping'] ?? 0),
                discount: (int) ($data['discount'] ?? 0),
                paymentMethod: (string) ($data['payment_method'] ?? 'cod'),
                note: isset($data['note']) ? (string) $data['note'] : null,
                conversationId: $conversationId,
                // the order form's (Selling, #112): a deposit is asked for with the order, and what the agent decided
                status: $terms?->awaitingDeposit === true ? OrderStatus::AwaitingDeposit : null,
                checks: $terms->checks ?? [],
                decisions: $terms->decisions ?? [],
            ), $actorId);
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['order' => [$e->getMessage()]]);
        }

        return [$order, $prefilled];
    }

    /** The customer's last address worth reusing: one fixed in chat or by a person, else a confident one. */
    private function previousAddress(string $contactId): ?Order
    {
        $fixed = Order::query()->where('contact_id', $contactId)->whereNotNull('address_fixed_at')->orderByDesc('address_fixed_at')->first();

        return $fixed ?? Order::query()->where('contact_id', $contactId)
            ->where('address_confidence', '>=', AddressNormaliser::lowBelow())
            ->orderByDesc('placed_at')->first();
    }
}
