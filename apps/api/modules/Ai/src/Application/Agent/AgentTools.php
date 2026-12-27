<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Agent;

use App\Support\Http\Problem;
use Modules\Ai\Domain\AgentAction;
use Modules\Ai\Domain\Guardrails;
use Modules\Ai\Domain\Llm\ToolCall;
use Modules\Ai\Domain\Llm\ToolDefinition;
use Modules\Ai\Infrastructure\Models\AiSettings;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Confirmation\Application\ConfirmOrder;
use Modules\Orders\Application\ChatOrders;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Throwable;

/**
 * The agent's hands (#259, #260, #262). Each tool runs through the owning module's Application classes, with the same
 * rules as a person, plus the agent's own fence:
 *  - only the conversation's own customer's orders (an order number of anyone else reads as not found);
 *  - prices and products only from the catalogue (the model names a product id and a quantity, never a price);
 *  - confirm only an order still waiting for confirmation, through the checks a Confirm button passes (Confirmation's
 *    ConfirmOrder: the risk line, the deposit); cancel only before it is ready to ship; edit only while Orders allows
 *    edits; every board rule (holds, deposits, address) still applies through ManageOrder;
 *  - a tool the seller didn't allow is never offered, and refused if asked for anyway.
 * The input is the model's and untrusted: every field is checked here. Each call is audited by the Responder.
 */
final class AgentTools
{
    /** The tools that change something: a person who takes over needs to know about them. */
    public const array CHANGES = ['confirm_order', 'cancel_order', 'edit_order', 'create_order'];

    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly ConfirmOrder $confirmOrder,
        private readonly ChatOrders $chatOrders,
        private readonly ProductCatalog $catalog,
    ) {}

    /** @return list<ToolDefinition> */
    public function definitions(AiSettings $settings): array
    {
        $orderNumber = ['type' => ['string', 'null'], 'description' => 'The order number the customer gave (e.g. 1042), or null for their latest order.'];
        $items = ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['product_id', 'quantity'],
            'properties' => ['product_id' => ['type' => 'string', 'description' => 'An id from search_products.'], 'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20]]]];
        $tools = [];
        if ($settings->allows(AgentAction::OrderStatus->value)) {
            $tools[] = self::tool('order_status', "Looks up the customer's own orders: status, items, total, delivery and tracking.", ['order_number' => $orderNumber]);
        }
        if ($settings->allows(AgentAction::Products->value) && $settings->use_catalog) {
            $tools[] = self::tool('search_products', 'Searches the store catalogue: titles, prices (minor and major units), stock and links. The only source of prices.',
                ['query' => ['type' => 'string', 'description' => 'Words from what the customer wants, in any language.']]);
        }
        if ($settings->allows(AgentAction::ConfirmOrder->value)) {
            $tools[] = self::tool('confirm_order', 'Confirms the customer\'s order when they clearly said yes to it.', ['order_number' => $orderNumber]);
        }
        if ($settings->allows(AgentAction::CancelOrder->value)) {
            $tools[] = self::tool('cancel_order', 'Cancels the customer\'s order when they clearly asked to, before it is ready to ship.', [
                'order_number' => $orderNumber, 'reason' => ['type' => 'string', 'enum' => ['customer_cancelled', 'changed_mind', 'price', 'duplicate', 'other']],
            ]);
        }
        if ($settings->allows(AgentAction::EditOrder->value) && $settings->use_catalog) {
            $tools[] = self::tool('edit_order', 'Replaces the items of the customer\'s order (before it ships) with catalogue products and quantities.', ['order_number' => $orderNumber, 'items' => $items]);
        }
        if ($settings->allows(AgentAction::CreateOrder->value) && $settings->use_catalog) {
            $tools[] = self::tool('create_order', 'Creates a cash-on-delivery order for the customer with catalogue products, after they agreed to the items and total.', [
                'items' => $items, 'note' => ['type' => ['string', 'null'], 'description' => 'A short note for the team (size, colour), or null.'],
            ]);
        }
        $tools[] = self::tool('handoff', 'Passes the chat to a person on the team: when the answer is not in the knowledge or tools, the customer is upset, asks for a person, or asks about something risky.', [
            'reason' => ['type' => 'string', 'enum' => ['no_answer', 'customer_upset', 'asked_for_person', 'sensitive', 'other']],
            'summary' => ['type' => 'string', 'description' => 'Two or three sentences for the team: what the customer wants and what was done.'],
        ]);

        return $tools;
    }

    public function run(ToolCall $call, AiSettings $settings, string $conversationId, string $contactId): ToolOutcome
    {
        $allowed = [
            'order_status' => AgentAction::OrderStatus, 'search_products' => AgentAction::Products, 'confirm_order' => AgentAction::ConfirmOrder,
            'cancel_order' => AgentAction::CancelOrder, 'edit_order' => AgentAction::EditOrder, 'create_order' => AgentAction::CreateOrder,
        ];
        if ($call->name !== 'handoff' && (! isset($allowed[$call->name]) || ! $settings->allows($allowed[$call->name]->value))) {
            return ToolOutcome::refused('tool-not-allowed', 'This action is not available. Offer to pass the chat to the team.');
        }

        try {
            return match ($call->name) {
                'order_status' => $this->status($contactId, $call->input),
                'search_products' => $this->products($call->input),
                'confirm_order' => $this->confirm($contactId, $call->input),
                'cancel_order' => $this->cancel($contactId, $call->input),
                'edit_order' => $this->edit($contactId, $call->input),
                'create_order' => $this->create($conversationId, $contactId, $call->input),
                default => new ToolOutcome('ok', ['handed_off' => true], null,
                    is_string($call->input['reason'] ?? null) ? mb_substr($call->input['reason'], 0, 32) : 'other',
                    is_string($call->input['summary'] ?? null) ? mb_substr($call->input['summary'], 0, 1000) : null),
            };
        } catch (Problem $e) {
            // a board rule said no (on hold, deposit due, address to fix, changed meanwhile…)
            return ToolOutcome::refused($e->problemCode, 'The store\'s rules do not allow this now ('.$e->problemCode.'). Offer to pass the chat to the team.');
        } catch (Throwable $e) {
            report($e);

            return new ToolOutcome('error', ['error' => 'failed', 'detail' => 'Something went wrong. Offer to pass the chat to the team.'], 'failed');
        }
    }

    /** @param array<string, mixed> $input */
    private function status(string $contactId, array $input): ToolOutcome
    {
        $orders = $this->select($contactId, $input, many: true);
        if ($orders === []) {
            return ToolOutcome::refused('order-not-found', 'No order of this customer has that number.');
        }

        return ToolOutcome::ok(['orders' => array_map(fn (OrderSnapshot $o): array => $this->present($o), $orders)]);
    }

    /** @param array<string, mixed> $input */
    private function products(array $input): ToolOutcome
    {
        $query = is_string($input['query'] ?? null) ? mb_substr(trim($input['query']), 0, 100) : '';
        $found = $this->catalog->search($query, 8);
        if ($found === [] && str_contains($query, ' ')) {
            // one word at a time: a customer's phrase rarely matches a title as a whole
            foreach (array_slice(array_filter(explode(' ', $query), fn (string $w): bool => mb_strlen($w) >= 3), 0, 4) as $word) {
                $found = [...$found, ...$this->catalog->search($word, 4)];
            }
            $found = array_values(array_column($found, null, 'id'));
        }

        return ToolOutcome::ok(['products' => array_map(fn (array $p): array => [
            'product_id' => $p['id'], 'title' => $p['title'], 'sku' => $p['sku'],
            'price' => $p['price'] === null ? null : Guardrails::moneyForms($p['price'], $p['currency']), 'currency' => $p['currency'],
            'in_stock' => $p['stock'] === null ? null : $p['stock'] > 0, 'url' => $p['url'],
        ], array_slice($found, 0, 8))]);
    }

    /** @param array<string, mixed> $input */
    private function confirm(string $contactId, array $input): ToolOutcome
    {
        $order = $this->select($contactId, $input)[0] ?? null;
        if ($order === null) {
            return ToolOutcome::refused('order-not-found', 'No order of this customer has that number.');
        }
        if ($order->status === OrderStatus::Confirmed) {
            return ToolOutcome::ok(['order' => $this->present($order), 'already' => true]);
        }
        if (! $order->status->isPendingConfirmation()) {
            return ToolOutcome::refused('not-awaiting-confirmation', 'This order is not waiting for confirmation.');
        }
        $result = $this->confirmOrder->byCustomer($order->id, 'ai_agent');
        if ($result === 'stock') {
            return ToolOutcome::refused('needs-person', 'Something in this order may be sold out, so it is not confirmed. Say that the team is checking and will get back to them; promise nothing.');
        }
        if (in_array($result, ['hold', 'call', 'settled'], true)) {
            return ToolOutcome::refused('needs-person', 'The team must look at this order before it is confirmed. Offer to pass the chat to the team.');
        }
        $now = $this->present($this->orders->find($order->id) ?? $order);

        // a deposit first: the customer was just asked for it in this chat
        return ToolOutcome::ok($result === 'deposit' ? ['order' => $now, 'confirmed' => false, 'waits_for_deposit' => true] : ['order' => $now, 'confirmed' => true]);
    }

    /** @param array<string, mixed> $input */
    private function cancel(string $contactId, array $input): ToolOutcome
    {
        $order = $this->select($contactId, $input)[0] ?? null;
        if ($order === null) {
            return ToolOutcome::refused('order-not-found', 'No order of this customer has that number.');
        }
        if (! $order->status->isPendingConfirmation() && $order->status !== OrderStatus::Confirmed) {
            return ToolOutcome::refused('too-late-to-cancel', 'This order is already being prepared or shipped: a person must handle it.');
        }
        $reason = CancelReason::tryFrom(is_string($input['reason'] ?? null) ? $input['reason'] : '') ?? CancelReason::CustomerCancelled;
        $this->manage->moveById($order->id, OrderStatus::Cancelled, null, 'whatsapp', 'ai_agent', $reason);

        return ToolOutcome::ok(['order' => $this->present($this->orders->find($order->id) ?? $order), 'cancelled' => true]);
    }

    /** @param array<string, mixed> $input */
    private function edit(string $contactId, array $input): ToolOutcome
    {
        $order = $this->select($contactId, $input)[0] ?? null;
        if ($order === null) {
            return ToolOutcome::refused('order-not-found', 'No order of this customer has that number.');
        }
        if (! ManageOrder::editable($order->status)) {
            return ToolOutcome::refused('order-not-editable', 'This order has shipped or was closed.');
        }
        $lines = $this->lines($input['items'] ?? null);
        if (! is_array($lines)) {
            return $lines;
        }
        $this->manage->editItems($order->id, array_map(fn (array $l): OrderItemInput => new OrderItemInput($l['title'], $l['quantity'], $l['unit_price'], $l['sku']), $lines),
            null, null, null, ['by' => 'ai_agent']);

        return ToolOutcome::ok(['order' => $this->present($this->orders->find($order->id) ?? $order), 'edited' => true]);
    }

    /** @param array<string, mixed> $input */
    private function create(string $conversationId, string $contactId, array $input): ToolOutcome
    {
        $lines = $this->lines($input['items'] ?? null);
        if (! is_array($lines)) {
            return $lines;
        }
        $note = is_string($input['note'] ?? null) ? mb_substr(trim($input['note']), 0, 500) : null;
        [$order] = $this->chatOrders->create($conversationId, $contactId, [
            'items' => array_map(fn (array $l): array => ['title' => $l['title'], 'sku' => $l['sku'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price']], $lines),
            'payment_method' => 'cod', 'note' => $note === null ? 'Created by the AI agent' : 'AI agent: '.$note,
        ], null);
        $snapshot = $this->orders->find($order->id);

        return ToolOutcome::ok(['order' => $snapshot === null ? ['id' => $order->id] : $this->present($snapshot), 'created' => true], orderCreated: true);
    }

    /**
     * Catalogue lines: each product must exist, be active, have a price, and be in stock when the store tracks stock.
     *
     * @return list<array{title: string, sku: string|null, quantity: int, unit_price: int}>|ToolOutcome
     */
    private function lines(mixed $items): array|ToolOutcome
    {
        if (! is_array($items) || $items === [] || count($items) > 10) {
            return ToolOutcome::refused('invalid-items', 'Give 1 to 10 items, each a product_id from search_products and a quantity.');
        }
        $wanted = [];
        foreach ($items as $i) {
            $id = is_array($i) && is_string($i['product_id'] ?? null) ? $i['product_id'] : null;
            $qty = is_array($i) && is_int($i['quantity'] ?? null) ? $i['quantity'] : 0;
            if ($id === null || $qty < 1 || $qty > 20) {
                return ToolOutcome::refused('invalid-items', 'Each item needs a product_id from search_products and a quantity from 1 to 20.');
            }
            $wanted[] = [$id, $qty];
        }
        $products = array_column($this->catalog->find(array_column($wanted, 0)), null, 'id');
        $lines = [];
        foreach ($wanted as [$id, $qty]) {
            $p = $products[$id] ?? null;
            if ($p === null || $p['price'] === null) {
                return ToolOutcome::refused('unknown-product', 'A product is not in the catalogue (or has no price). Search again.');
            }
            if ($p['stock'] !== null && $p['stock'] < $qty) {
                return ToolOutcome::refused('out-of-stock', 'Not enough stock of '.$p['title'].'.');
            }
            $lines[] = ['title' => $p['title'], 'sku' => $p['sku'], 'quantity' => $qty, 'unit_price' => $p['price']];
        }

        return $lines;
    }

    /**
     * The customer's orders matching the number (or their latest).
     *
     * @param  array<string, mixed>  $input
     * @return list<OrderSnapshot>
     */
    private function select(string $contactId, array $input, bool $many = false): array
    {
        $recent = $this->orders->recentForContact($contactId, 20);
        $number = is_string($input['order_number'] ?? null) ? ltrim(trim($input['order_number']), '#') : '';
        if ($number === '') {
            return array_slice($recent, 0, $many ? 3 : 1);
        }

        return array_values(array_filter($recent, fn (OrderSnapshot $o): bool => ltrim($o->number, '#') === $number));
    }

    /** @return array<string, mixed> */
    private function present(OrderSnapshot $o): array
    {
        return [
            'order_number' => $o->number, 'status' => $o->status->value, 'payment_method' => $o->paymentMethod,
            'total' => Guardrails::moneyForms($o->total, $o->currency), 'currency' => $o->currency,
            'items' => $this->orders->items($o->id), 'needs_address' => $o->needsAddress(), 'on_hold' => $o->held,
            'delivery_status' => $o->deliveryStatus?->value, 'courier' => $o->courier, 'tracking_url' => $o->trackingUrl,
            'placed_at' => $o->placedAt?->format('Y-m-d'),
        ];
    }

    /** @param array<string, array<string, mixed>> $properties */
    private static function tool(string $name, string $description, array $properties): ToolDefinition
    {
        return new ToolDefinition($name, $description, [
            'type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false,
        ]);
    }
}
