<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\Addresses\Application\AddressRules;
use Modules\Addresses\Domain\Address;
use Modules\Commerce\Application\Catalog\BuiltInCatalog;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Confirmation\Application\ConfirmationOutlook;
use Modules\Confirmation\Application\DepositFlow;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\ChatOrders;
use Modules\Orders\Application\ChatOrderTerms;
use Modules\Orders\Application\OrderPresenter;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\OrderStatus;
use Modules\Payments\Application\Deposits;
use Modules\Risk\Application\ScoreOrder;
use Modules\Selling\Application\Jobs\AskFormDeposit;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * The order form inside a chat (#112): an agent picks products (or types them), Trik works out everything else.
 *
 *  - **Prices are the server's.** The form sends products, variants and quantities; names, prices, the delivery fee and the
 *    totals are read here every time (`quote()`), in the workspace's currency, in integer minor units. What the agent saw has
 *    a `version`; placing an order that no longer prices the same is 409 `order-form-changed` with the new quote.
 *  - **Typed by hand:** a line the catalogue doesn't have, a discount, and a delivery fee where no rate covers the place. Who
 *    typed how much is on the order's timeline (`discount_typed`, `shipping_typed`).
 *  - **Sold out is a warning.** The order can be sent knowingly (`sell_without_stock`): Trik takes what is there and never goes
 *    below zero, the order says so (`stock_accepted_at`, the check `sold_without_stock`, the timeline) and the customer's
 *    Confirm isn't held for it (#199).
 *  - **One form is one order.** `form_id` is unique per workspace: a double tap, a retry after a lost answer or the same form
 *    sent again with something changed gets the order that was made, never a second one.
 *  - **One message.** A cash-on-delivery order goes to the confirmation engine. With a deposit the order starts out waiting for
 *    it, so the only message is the deposit's. A paid order gets none. A server that dies between the order and its deposit
 *    leaves AskFormDeposit on the queue, put there before the order was committed.
 *
 * Works with `orders` alone. `chat_commerce` adds the catalogue and the delivery rates, `deposits` the deposit, `risk` the score.
 *
 * @phpstan-import-type Row from ProductCatalog
 *
 * @phpstan-type Line array{product_id: string|null, variant_id: string|null, title: string|null, variant: string|null, sku: string|null, source: 'builtin'|'store'|'typed'|null, quantity: int, unit_price: int|null, total: int|null, stock: int|null, short: int, problem: string|null, swaps: list<array{variant_id: string, title: string, price: int|null, stock: int|null}>}
 * @phpstan-type Quote array{version: string, currency: string, lines: list<Line>, subtotal: int, shipping: array{source: 'rate'|'typed'|'missing', reason: string|null, fee: int|null, min_days: int|null, max_days: int|null}, discount: int, total: int, payment: string, deposit: array{amount: int, rest: int, suggested: int, method: string, instructions: bool}|null, collect: int, risk: array{score: int, threshold: int, flagged: bool}|null, short: bool, problems: list<string>, ready: bool}
 */
final class OrderForm
{
    public const int MAX_LINES = Cart::MAX_LINES;

    /** Another try may ask for a form's deposit when the first one left no trace for this long (it died halfway). */
    private const int DEPOSIT_RETRY_SECONDS = 120;

    public function __construct(
        private readonly ProductCatalog $catalog,
        private readonly BuiltInCatalog $builtIn,
        private readonly ShippingRates $rates,
        private readonly ConversationReader $conversations,
        private readonly ContactDirectory $contacts,
        private readonly ChatOrders $chatOrders,
        private readonly OrderReader $orders,
        private readonly OrderPresenter $presenter,
        private readonly DepositFlow $deposits,
        private readonly Deposits $made,
        private readonly ConfirmationOutlook $outlook,
        private readonly ScoreOrder $risk,
        private readonly WorkspaceLocale $locale,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array<string, list<mixed>> */
    public static function rules(bool $place): array
    {
        return [
            'items' => [$place ? 'required' : 'present', 'array', ...($place ? ['min:1'] : []), 'max:'.self::MAX_LINES],
            // a product of the catalogue (its price is Trik's to say) or a typed line
            'items.*' => ['array:product_id,variant_id,title,variant,unit_price,quantity'],
            'items.*.product_id' => ['nullable', 'uuid'],
            'items.*.variant_id' => ['nullable', 'string', 'max:64'],
            'items.*.title' => ['nullable', 'required_without:items.*.product_id', 'prohibits:items.*.product_id', 'string', 'min:1', 'max:255'],
            'items.*.variant' => ['nullable', 'prohibits:items.*.product_id', 'string', 'max:255'],
            'items.*.unit_price' => ['nullable', 'required_without:items.*.product_id', 'prohibits:items.*.product_id', 'integer', 'min:0', 'max:100000000'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.Carts::MAX_QUANTITY],
            // only used where no rate covers the place
            'shipping' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'discount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'payment' => ['sometimes', 'in:cod,deposit,paid'],
            'deposit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            ...AddressRules::for('address'),
            'address' => ['sometimes', 'nullable', 'array'],
            // pricing: what this very form took already (its answer was lost) still counts as there
            'form_id' => [$place ? 'required' : 'sometimes', 'uuid'],
            ...($place ? [
                'version' => ['required', 'string', 'max:64'],
                'sell_without_stock' => ['sometimes', 'boolean'],
                'customer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ] : []),
        ];
    }

    /** The conversation's customer (404 when it isn't in this workspace; 409 when it isn't linked to a customer yet). */
    public function contactOf(string $conversationId): string
    {
        return $this->conversations->contactOf($conversationId) ?? throw ($this->conversations->channelOf($conversationId) === null
            ? Problem::notFound() : Problem::conflict('conversation-not-linked', 'This person is not linked to a customer yet. Link them first.'));
    }

    /**
     * What the form opens with: the customer, their last good address, and what this shop can do.
     *
     * @return array<string, mixed>
     */
    public function start(string $contactId): array
    {
        $draft = $this->chatOrders->draft($contactId);
        $catalogue = $this->mayPick();

        return [
            ...$draft,
            'currency' => $this->currency(),
            'catalogue' => [
                'available' => $catalogue,
                'has_products' => $catalogue && $this->catalog->hasProducts(),
                'can_add' => $this->selling() && Gate::allows('commerce.catalog.manage'),
            ],
            'rates' => ['available' => $this->selling(), 'can_add' => $this->selling() && Gate::allows('selling.settings.manage')],
            'payments' => $this->depositsAllowed() ? ['cod', 'deposit', 'paid'] : ['cod', 'paid'],
            'confirmation' => $this->outlook->before($draft['customer_phone']),
        ];
    }

    /**
     * The order as it would be now.
     *
     * @param  array<string, mixed>  $data  validated with rules()
     * @param  bool  $withRisk  not while an order is being placed: it says nothing new, and rows are locked
     * @return Quote
     */
    public function quote(string $contactId, array $data, bool $withRisk = true): array
    {
        $currency = $this->currency();
        [$lines, $weight, $problems] = $this->lines(self::items($data), $currency, $this->held($contactId, $data));
        $subtotal = array_sum(array_map(fn (array $l): int => $l['total'] ?? 0, $lines));
        $discount = (int) ($data['discount'] ?? 0);
        $address = $this->address($contactId, $data);

        $shipping = $this->shipping($address, $weight, max(0, $subtotal - $discount), isset($data['shipping']) ? (int) $data['shipping'] : null);
        $fee = $shipping['fee'] ?? 0;
        if ($lines === []) {
            $problems[] = 'no-items';
        }
        if ($shipping['fee'] === null) {
            $problems[] = 'needs-fee';
        }
        if ($discount > $subtotal + $fee) {
            $problems[] = 'discount-too-large';
        }
        $total = max(0, $subtotal + $fee - $discount);

        $payment = is_string($data['payment'] ?? null) ? $data['payment'] : 'cod';
        $deposit = null;
        if ($payment === 'deposit') {
            if (! $this->depositsAllowed()) {
                $problems[] = 'deposit-unavailable';
            } else {
                $suggested = $this->deposits->suggest($total);
                $amount = isset($data['deposit']) ? (int) $data['deposit'] : $suggested['amount'];
                if ($amount > $total || $amount < 1) {
                    $problems[] = 'deposit-too-large';
                }
                $deposit = ['amount' => $amount, 'rest' => max(0, $total - $amount), 'suggested' => $suggested['amount'], 'method' => $suggested['method'], 'instructions' => $suggested['instructions']];
            }
        }
        $problems = array_values(array_unique($problems));

        $quote = [
            'version' => '', 'currency' => $currency, 'lines' => $lines, 'subtotal' => $subtotal, 'shipping' => $shipping, 'discount' => $discount, 'total' => $total,
            'payment' => $payment, 'deposit' => $deposit, 'collect' => $payment === 'paid' ? 0 : ($deposit['rest'] ?? $total),
            'risk' => $lines === [] || ! $withRisk ? null : $this->score($contactId, $total, $payment === 'paid', $address),
            'short' => array_filter($lines, fn (array $l): bool => $l['short'] > 0) !== [],
            'problems' => $problems, 'ready' => $problems === [],
        ];
        $quote['version'] = self::version($quote);

        return $quote;
    }

    /**
     * The order, and what the customer gets: one transaction for the stock, the order and the form's own row, then the
     * deposit (its link may be made at a gateway, so never while rows are locked).
     *
     * @param  array<string, mixed>  $data  validated with rules(place: true)
     * @return array{order: array<string, mixed>, repeated: bool, deposit: array<string, mixed>|null, deposit_failed: bool, confirmation: array<string, mixed>}
     *
     * @throws Problem 409 `order-form-changed`, `order-form-not-ready`, `out-of-stock` (each with `quote`; its `risk` is null)
     */
    public function place(string $conversationId, string $contactId, array $data, ?string $actorId): array
    {
        $formId = strtolower((string) $data['form_id']);
        $cart = $this->placed($formId, $conversationId);
        $repeated = $cart !== null;
        if ($cart === null) {
            try {
                $cart = DB::transaction(fn (): Cart => $this->record($formId, $conversationId, $contactId, $data, $actorId));
            } catch (UniqueConstraintViolationException $e) {
                // the same form a moment earlier: that order is the answer
                $cart = $this->placed($formId, $conversationId) ?? throw $e;
                $repeated = true;
            }
        }
        $orderId = (string) $cart->order_id;
        [$deposit, $failed] = $this->askDeposit($cart, $orderId, isset($data['deposit']) ? (int) $data['deposit'] : null, $actorId);
        $order = $this->presenter->byId($orderId) ?? throw Problem::notFound();
        $phone = $this->orders->find($orderId)->customerPhone ?? '';

        return ['order' => $order, 'repeated' => $repeated, 'deposit' => $deposit, 'deposit_failed' => $failed, 'confirmation' => $this->outlook->after($orderId, $phone)];
    }

    /** The order this form already made, if any. */
    private function placed(string $formId, string $conversationId): ?Cart
    {
        /** @var Cart|null $cart */
        $cart = Cart::query()->where('form_id', $formId)->whereNotNull('order_id')->first();
        if ($cart !== null && $cart->conversation_id !== $conversationId) {
            throw Problem::conflict('order-form-used', 'This form already made an order in another conversation. Open a new one.');
        }

        return $cart;
    }

    /** @param array<string, mixed> $data */
    private function record(string $formId, string $conversationId, string $contactId, array $data, ?string $actorId): Cart
    {
        // first, so a second send of the form waits here and then finds this one's order
        $cart = Cart::query()->create([
            'conversation_id' => $conversationId, 'contact_id' => $contactId, 'status' => 'checked_out', 'origin' => 'agent', 'items' => [],
            'payment_method' => ($data['payment'] ?? 'cod') === 'paid' ? 'prepaid' : 'cod', 'form_id' => $formId, 'created_by' => $actorId, 'checked_out_by' => $actorId, 'checked_out_at' => now(),
        ]);

        // the stock read by the quote below is the stock taken
        $this->builtIn->lock(array_values(array_filter(array_map(self::reference(...), self::items($data)))));
        $quote = $this->quote($contactId, $data, withRisk: false);
        if (! hash_equals($quote['version'], (string) $data['version'])) {
            throw Problem::make(409, 'order-form-changed', 'A price, the stock or the delivery fee changed since you saw it.', ['quote' => $quote]);
        }
        if (! $quote['ready']) {
            throw Problem::make(409, 'order-form-not-ready', 'The order can\'t be saved yet: '.implode(', ', $quote['problems']).'.', ['quote' => $quote]);
        }
        if ($quote['short'] && ($data['sell_without_stock'] ?? false) !== true) {
            throw Problem::make(409, 'out-of-stock', 'Something in this order ran out. Send it knowingly, or swap it.', ['quote' => $quote]);
        }

        $products = array_values(array_filter($quote['lines'], fn (array $l): bool => $l['product_id'] !== null));
        $taken = $this->builtIn->takeWhatIsThere(array_map(fn (array $l): array => ['product_id' => (string) $l['product_id'], 'variant_id' => $l['variant_id'], 'quantity' => $l['quantity']], $products));

        [$order] = $this->chatOrders->create($conversationId, $contactId, [
            'items' => array_map(fn (array $l): array => [
                'title' => mb_substr((string) $l['title'], 0, 255), 'sku' => $l['sku'], 'variant' => $l['variant'], 'quantity' => $l['quantity'], 'unit_price' => (int) $l['unit_price'],
                'external_id' => $l['product_id'] === null ? null : Checkout::reference($l['product_id'], $l['variant_id']),
            ], $quote['lines']),
            'shipping' => (int) $quote['shipping']['fee'],
            'discount' => $quote['discount'],
            'payment_method' => $quote['payment'] === 'paid' ? 'prepaid' : 'cod',
            'currency' => $quote['currency'],
            'note' => $data['note'] ?? null,
            'customer_name' => $data['customer_name'] ?? null,
            'stock_accepted' => $quote['short'],
            ...(is_array($data['address'] ?? null) ? ['address' => $data['address']] : []),
        ], $actorId, new ChatOrderTerms(
            awaitingDeposit: $quote['payment'] === 'deposit',
            checks: $quote['short'] ? ['sold_without_stock'] : [],
            decisions: self::decisions($quote),
        ));

        $items = [];
        foreach ($products as $i => $l) {
            // what a cancelled order gives back is what was taken, not what was sold
            $items[] = ['id' => (string) Str::uuid7(), 'product_id' => (string) $l['product_id'], 'variant_id' => $l['variant_id'], 'quantity' => $taken[$i]];
        }
        $cart->fill(['items' => $items, 'order_id' => $order->id, 'stock_taken' => true])->save();
        if ($quote['deposit'] !== null) {
            AskFormDeposit::dispatch($cart->id, $quote['deposit']['amount'], $actorId)->beforeCommit()->delay(self::DEPOSIT_RETRY_SECONDS + 60);
        }

        return $cart;
    }

    /**
     * Asks for the deposit once per form. The order is saved by now: a gateway that doesn't answer falls back to a transfer,
     * and if that fails too the order stays and says so (the team asks from the order).
     *
     * @return array{0: array<string, mixed>|null, 1: bool} the deposit, and whether asking failed
     */
    private function askDeposit(Cart $cart, string $orderId, ?int $wanted, ?string $actorId): array
    {
        // the order says whether it waits for one, not this request: the form may come back changed
        $order = $this->orders->find($orderId);
        $open = $order === null ? null : $this->asked($orderId);
        if ($order === null || $open !== null || $order->status !== OrderStatus::AwaitingDeposit) {
            return [$open, false];
        }
        // one try at a time, whatever the client does
        $mine = Cart::query()->whereKey($cart->id)->where(fn ($q) => $q->whereNull('deposit_asked_at')->orWhere('deposit_asked_at', '<', now()->subSeconds(self::DEPOSIT_RETRY_SECONDS)))
            ->update(['deposit_asked_at' => now()]);
        if ($mine === 0) {
            // the first send is at it this moment, as a rule: its deposit is a better answer than none
            for ($i = 0; $open === null && $i < 10; $i++) {
                Sleep::for(300)->milliseconds();
                $open = $this->asked($orderId);
            }

            return [$open, false];
        }
        $amount = $wanted !== null ? min($wanted, $order->codAmount) : $this->deposits->suggest($order->codAmount)['amount'];
        foreach ([[], ['method' => 'manual']] as $how) {
            try {
                return [$this->deposits->request($order, 'agent', $actorId, [...$how, 'mode' => 'fixed', 'value' => $amount])[0], false];
            } catch (Throwable $e) {
                report($e);
                $open = $this->asked($orderId);
                if ($open !== null) {
                    return [$open, false]; // it was made: only what came after it failed
                }
            }
        }
        // the agent is told, and asks from the order: nothing asks behind their back any more
        Cart::query()->whereKey($cart->id)->update(['deposit_asked_at' => now()->addDay()]);

        return [null, true];
    }

    /**
     * The order's deposit, with what became of its message: a form sent again must not say that a skipped one went out.
     *
     * @return array<string, mixed>|null
     */
    private function asked(string $orderId): ?array
    {
        $deposit = $this->made->latest($orderId);
        $told = $deposit === null ? null : OrderTimeline::latest($orderId, 'deposit_message');

        return $told === null || ($told['deposit_id'] ?? null) !== $deposit['id'] ? $deposit : [...$deposit, 'message' => $told['result'] ?? null];
    }

    /** The deposit of a form whose request never got to it (AskFormDeposit, minutes later): nothing to do when it did. */
    public function askLeftDeposit(string $cartId, int $amount, ?string $actorId): void
    {
        /** @var Cart|null $cart */
        $cart = Cart::query()->whereKey($cartId)->whereNotNull('order_id')->where('checked_out_at', '<=', now()->subSeconds(self::DEPOSIT_RETRY_SECONDS))->first();
        if ($cart !== null) {
            $this->askDeposit($cart, (string) $cart->order_id, $amount, $actorId);
        }
    }

    /**
     * What a person decided, for the order's history: the discount, a fee no rate gave, and goods sold without stock.
     *
     * @param  Quote  $quote
     * @return list<array{type: string, data: array<string, mixed>}>
     */
    private static function decisions(array $quote): array
    {
        $out = [];
        if ($quote['discount'] > 0) {
            $out[] = ['type' => 'discount_typed', 'data' => ['amount' => $quote['discount'], 'currency' => $quote['currency']]];
        }
        if ($quote['shipping']['source'] === 'typed') {
            $out[] = ['type' => 'shipping_typed', 'data' => ['amount' => (int) $quote['shipping']['fee'], 'currency' => $quote['currency'], 'reason' => $quote['shipping']['reason']]];
        }
        $short = array_values(array_filter($quote['lines'], fn (array $l): bool => $l['short'] > 0));
        if ($short !== []) {
            $out[] = ['type' => 'sold_without_stock', 'data' => ['items' => array_map(fn (array $l): array => [
                'title' => $l['title'], 'variant' => $l['variant'], 'quantity' => $l['quantity'], 'missing' => $l['short'],
            ], $short)]];
        }

        return $out;
    }

    /**
     * The lines as the catalogue has them now (one query for all), typed lines as they are.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, int>  $held  held()
     * @return array{0: list<Line>, 1: int, 2: list<string>} the lines, the parcel's weight in grams, what is wrong
     */
    private function lines(array $items, string $currency, array $held): array
    {
        $ids = array_values(array_filter(array_map(fn (array $i): ?string => is_string($i['product_id'] ?? null) ? strtolower($i['product_id']) : null, $items)));
        $products = [];
        foreach ($ids === [] || ! $this->mayPick() ? [] : $this->catalog->find($ids) as $p) {
            $products[$p['id']] = self::withHeld($p, $held);
        }
        $default = SellingSettings::current()->default_weight_grams;
        $lines = [];
        $problems = [];
        $weight = 0;
        $left = [];
        foreach ($items as $item) {
            $quantity = (int) $item['quantity'];
            if (! is_string($item['product_id'] ?? null)) {
                $price = (int) $item['unit_price'];
                $weight += $default * $quantity;
                $lines[] = ['product_id' => null, 'variant_id' => null, 'title' => trim((string) $item['title']), 'variant' => is_string($item['variant'] ?? null) && trim($item['variant']) !== '' ? trim($item['variant']) : null,
                    'sku' => null, 'source' => 'typed', 'quantity' => $quantity, 'unit_price' => $price, 'total' => $price * $quantity, 'stock' => null, 'short' => 0, 'problem' => null, 'swaps' => []];

                continue;
            }
            $id = strtolower($item['product_id']);
            $p = $products[$id] ?? null;
            $variantId = is_string($item['variant_id'] ?? null) && $item['variant_id'] !== '' ? $item['variant_id'] : null;
            if ($variantId === null && $p !== null && count($p['variants']) === 1) {
                $variantId = $p['variants'][0]['id'];
            }
            $variant = $p === null || $variantId === null ? null : ProductCatalog::variant($p, $variantId);
            $price = $p === null ? null : ProductCatalog::priceOf($p, $variantId);
            $stock = $p === null ? null : ProductCatalog::stockOf($p, $variantId);
            $problem = match (true) {
                $p === null || ($variantId !== null && $variant === null) => 'unavailable',
                $variantId === null && $p['variants'] !== [] => 'variant-required',
                $price === null => 'no-price',
                $p['currency'] !== '' && $p['currency'] !== $currency => 'currency-mismatch',
                default => null,
            };
            $short = 0;
            if ($problem !== null) {
                $problems[] = $problem;
                $price = $problem === 'currency-mismatch' ? null : $price; // another currency's number would read as ours
            } else {
                $weight += ($p['weight_grams'] ?? $default) * $quantity;
                if ($stock !== null) {
                    $key = $id.'|'.$variantId; // two lines of one thing share its stock
                    $left[$key] ??= max(0, $stock);
                    $short = max(0, $quantity - $left[$key]);
                    $left[$key] = max(0, $left[$key] - $quantity);
                }
            }
            $lines[] = [
                'product_id' => $id, 'variant_id' => $variantId, 'title' => $p['title'] ?? null, 'variant' => $variant['title'] ?? null, 'sku' => $variant['sku'] ?? ($p['sku'] ?? null),
                'source' => $p === null ? null : ($p['source'] === 'builtin' ? 'builtin' : 'store'), 'quantity' => $quantity, 'unit_price' => $price, 'total' => $price === null || $problem !== null ? null : $price * $quantity,
                'stock' => $stock === null ? null : max(0, $stock), 'short' => $short, 'problem' => $problem,
                'swaps' => $p !== null && ($short > 0 || $problem === 'variant-required' || ($problem === 'unavailable')) ? self::swaps($p, $variantId) : [],
            ];
        }

        return [$lines, $weight, $problems];
    }

    /**
     * What this form's own order took from the stock, when the order was made and the answer never arrived: priced again, the
     * last piece would look sold out because this very form has it. Nothing once the order gave it back.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int> pieces by "product|variant"
     */
    private function held(string $contactId, array $data): array
    {
        if (! is_string($data['form_id'] ?? null)) {
            return [];
        }
        /** @var Cart|null $cart */
        $cart = Cart::query()->where('form_id', strtolower($data['form_id']))->where('contact_id', $contactId)->whereNotNull('order_id')->whereNull('stock_returned_at')->first();
        $held = [];
        foreach ($cart->items ?? [] as $i) {
            $key = $i['product_id'].'|'.($i['variant_id'] ?? '');
            $held[$key] = ($held[$key] ?? 0) + (int) $i['quantity'];
        }

        return $held;
    }

    /**
     * @param  Row  $product
     * @param  array<string, int>  $held
     * @return Row
     */
    private static function withHeld(array $product, array $held): array
    {
        if ($held === []) {
            return $product;
        }
        $own = $held[$product['id'].'|'] ?? 0;
        $product['stock'] = $product['stock'] === null ? null : $product['stock'] + $own;
        $product['variants'] = array_map(fn (array $v): array => [...$v, 'stock' => $v['stock'] === null ? null : $v['stock'] + ($held[$product['id'].'|'.$v['id']] ?? 0)], $product['variants']);

        return $product;
    }

    /**
     * The product's other sizes and colours that are there.
     *
     * @param  Row  $product
     * @return list<array{variant_id: string, title: string, price: int|null, stock: int|null}>
     */
    private static function swaps(array $product, ?string $variantId): array
    {
        $out = [];
        foreach ($product['variants'] as $v) {
            if ($v['id'] !== $variantId && ($v['stock'] === null || $v['stock'] > 0)) {
                $out[] = ['variant_id' => $v['id'], 'title' => $v['title'], 'price' => $v['price'] ?? $product['price'], 'stock' => $v['stock']];
            }
        }

        return array_slice($out, 0, 6);
    }

    /**
     * The delivery fee: the seller's rate where one covers the place, else what the agent types.
     *
     * @return array{source: 'rate'|'typed'|'missing', reason: string|null, fee: int|null, min_days: int|null, max_days: int|null} `reason`: why there is no rate (`off`, `no-rates`, `no-address`, `not-covered`)
     */
    private function shipping(Address $address, int $weight, int $subtotal, ?int $typed): array
    {
        $reason = 'off';
        if ($this->selling()) {
            try {
                $quote = $this->rates->quote($address->regionCode(), $address->area, $weight, $subtotal);
                if ($quote['quoted']) {
                    return ['source' => 'rate', 'reason' => null, 'fee' => $quote['fee'], 'min_days' => $quote['min_days'], 'max_days' => $quote['max_days']];
                }
                $reason = 'no-rates';
            } catch (Problem) {
                $reason = $address->regionCode() === null ? 'no-address' : 'not-covered';
            }
        }

        return ['source' => $typed === null ? 'missing' : 'typed', 'reason' => $reason, 'fee' => $typed, 'min_days' => null, 'max_days' => null];
    }

    /**
     * Where it goes: the form's address, else the customer's last good one (as the order itself is made).
     *
     * @param  array<string, mixed>  $data
     */
    private function address(string $contactId, array $data): Address
    {
        if (is_array($data['address'] ?? null)) {
            return Address::fromArray($data['address']);
        }
        $draft = $this->chatOrders->draft($contactId)['address'];

        return $draft === null ? new Address : Address::fromArray(array_intersect_key($draft, array_flip(['raw', 'country', 'region', 'governorate', 'area', 'street', 'building', 'floor', 'apartment', 'landmark'])));
    }

    /** @return array{score: int, threshold: int, flagged: bool}|null the refusal risk, where the shop has it */
    private function score(string $contactId, int $total, bool $prepaid, Address $address): ?array
    {
        if ($prepaid || $total <= 0 || ! EnsureFeatureEnabled::enabled('risk', $this->tenant->require())) {
            return null;
        }
        $phone = $this->contacts->find([$contactId])[$contactId]['phone'] ?? '';
        $known = array_filter($address->toArray(), fn (?string $v): bool => $v !== null) !== [];
        $estimate = $this->risk->estimate($phone, $total, false, $known ? $address : null);

        return ['score' => $estimate['score']->score, 'threshold' => $estimate['threshold'], 'flagged' => $estimate['score']->score >= $estimate['threshold']];
    }

    /**
     * What the agent agreed to, in one value: any change of it is shown before the order is placed. Not the risk (it moves
     * by the hour) nor the stock itself, only whether something is missing.
     *
     * @param  array<string, mixed>  $quote
     */
    private static function version(array $quote): string
    {
        /** @var list<Line> $lines */
        $lines = $quote['lines'];
        /** @var array{source: string, fee: int|null} $shipping */
        $shipping = $quote['shipping'];
        /** @var array{amount: int}|null $deposit */
        $deposit = $quote['deposit'];

        return substr(hash('sha256', (string) json_encode([
            array_map(fn (array $l): array => [$l['product_id'], $l['variant_id'], $l['title'], $l['variant'], $l['quantity'], $l['unit_price'], $l['short'], $l['problem']], $lines),
            $quote['currency'], $quote['subtotal'], $shipping['source'], $shipping['fee'], $quote['discount'], $quote['total'], $quote['payment'], $deposit['amount'] ?? null,
        ], JSON_INVALID_UTF8_SUBSTITUTE)), 0, 32);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private static function items(array $data): array
    {
        /** @var array<array-key, array<string, mixed>> $items */
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        return array_values($items);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{product_id: string, variant_id: string|null, quantity: int}|null
     */
    private static function reference(array $item): ?array
    {
        return is_string($item['product_id'] ?? null)
            ? ['product_id' => strtolower($item['product_id']), 'variant_id' => is_string($item['variant_id'] ?? null) ? $item['variant_id'] : null, 'quantity' => (int) $item['quantity']]
            : null;
    }

    private function selling(): bool
    {
        return EnsureFeatureEnabled::enabled('chat_commerce', $this->tenant->require());
    }

    /** Products of the catalogue, for who may see them; others type their lines. */
    private function mayPick(): bool
    {
        return $this->selling() && Gate::allows('commerce.catalog.view');
    }

    private function depositsAllowed(): bool
    {
        return $this->deposits->enabled() && Gate::allows('payments.deposits.record');
    }

    private function currency(): string
    {
        return $this->locale->get($this->tenant->require())['currency'];
    }
}
